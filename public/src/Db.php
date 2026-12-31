<?php
declare(strict_types=1);

require_once __DIR__ . '/Config.php';
// The connection is a thin PDO subclass that counts write queries for the
// admin load gauges (see Load). Requiring it here keeps Load available in
// every request (endpoint -> Util -> Db -> Load), the cycle is load-safe:
// nothing extends across it.
require_once __DIR__ . '/Load.php';

final class Db
{
    // Highest step of the migration ladder below.
    private const SCHEMA_VERSION = 56;

    private static ?PDO $pdo = null;
    private static float $bootUs = 0.0;

    /**
     * What opening the database cost this request, in microseconds. Every
     * request pays it before doing any work, which makes it the biggest
     * single cost of a short endpoint - and the one number that cannot be
     * measured on a developer box, because it is dominated by the host's
     * file system. The Properties card reports it from the real server.
     * The first request after a deploy also carries the migration.
     */
    public static function bootUs(): float
    {
        return self::$bootUs;
    }

    /**
     * How long a contended write waits for the single writer, in SECONDS.
     *
     * Seconds because that is the unit PDO takes: the sqlite driver hands
     * PDO::ATTR_TIMEOUT straight to sqlite3_busy_timeout as lval * 1000,
     * with no statement to parse, where the PRAGMA of the same name costs
     * a prepare and a step to reach the same C call.
     *
     * A contended write that runs out of it throws SQLITE_BUSY. Nothing
     * catches that per-statement, so it surfaces as the generic 500
     * "server fault" and the write is simply lost - a dropped signal or
     * game message. Hence both the high ceiling and Db::retry() on the
     * writes that matter; still low enough that a real database stall
     * frees workers rather than pinning the whole pool.
     */
    private const BUSY_SEC = 1;

    /**
     * The data dir sits in the docroot; the .htaccess written here is what
     * keeps Apache from serving it, exactly as src/.htaccess does for the
     * sources. php -S ignores it, like every .htaccess. Called before the
     * database is opened and before the admin session store is created
     * under it (Auth::startSession), so neither finds the dir unshielded.
     */
    public static function ensureDataDir(): void
    {
        if (!is_dir(FOK_DATA_DIR)) {
            mkdir(FOK_DATA_DIR, 0770, true);
        }
        if (!is_file(FOK_DATA_DIR . '/.htaccess')) {
            file_put_contents(FOK_DATA_DIR . '/.htaccess', "Require all denied\n");
        }
    }

    public static function get(): PDO
    {
        if (self::$pdo === null) {
            $t = microtime(true);
            // The CPU baseline for this request: opening the database is the
            // first shared work every endpoint does, so what is measured
            // from here is the request's own burn and not the worker's whole
            // life (see Load::markStart).
            Load::markStart();
            self::ensureDataDir();
            $pdo = new LoadPDO('sqlite:' . FOK_DB_FILE, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_STATEMENT_CLASS => [LoadStatement::class],
                PDO::ATTR_TIMEOUT => self::BUSY_SEC,
            ]);
            $pdo->exec('PRAGMA journal_mode = WAL');
            // NORMAL (vs the WAL default FULL) drops the fsync on every
            // commit, syncing only at checkpoint: it shortens how long each
            // write holds the single writer, which is the contention ceiling
            // behind the FPM worker pool. Safe here - a power loss can lose
            // only the last transaction (monitoring counters), never corrupt
            // the file, and never on a mere application crash.
            $pdo->exec('PRAGMA synchronous = NORMAL');
            $pdo->exec('PRAGMA foreign_keys = ON');
            self::migrate($pdo);
            // Everything above is the price of having a connection at all,
            // paid identically by every request; the query count starts from
            // a working one (see Load::openDone).
            Load::openDone();
            self::$pdo = $pdo;
            self::$bootUs = (microtime(true) - $t) * 1e6;
        }
        return self::$pdo;
    }

    // Every table the "DB entries" gauge sums. The signal mailbox, the
    // tracked connections, the quick-match queue and the presence-counter
    // cache are not here: they live in shared memory, not in any table (see
    // Signals, ConnTrack and Matchmaking).
    private const COUNTED = ['players', 'scores', 'duels',
        'counters', 'alerts', 'settings', 'admin_fails', 'friends',
        'starts', 'items', 'matches', 'ledger', 'item_disputes',
        'events', 'event_members', 'event_results', 'ident', 'turn_mints', 'blocks', 'reports'];

    /**
     * How many rows each table above holds, in ONE statement rather than a
     * COUNT per table; COUNTED is a fixed allowlist and never user input.
     * The Statistics card reads its own figures out of the same answer, so
     * no table is walked twice for one tick.
     * @return array<string, int> table => rows
     */
    public static function tableCounts(): array
    {
        $row = self::get()->query(
            'SELECT ' . implode(', ', array_map(
                static fn($t) => "(SELECT COUNT(*) FROM $t) AS $t",
                self::COUNTED
            ))
        )->fetch();
        $out = [];
        foreach (self::COUNTED as $t) {
            $out[$t] = (int)($row[$t] ?? 0);
        }
        return $out;
    }

    /** How many rows the database holds, over every table above. */
    public static function rowCount(): int
    {
        return array_sum(self::tableCounts());
    }

    // Restore replaces the database file, so the handle must be droppable.
    public static function close(): void
    {
        self::$pdo = null;
    }

    // The ladder only moves forward, so this is also the newest schema a
    // restored file may carry (see Backup::verify).
    public static function schemaVersion(): int
    {
        return self::SCHEMA_VERSION;
    }

    /**
     * A write that is worth SKIPPING rather than waiting for. Takes the
     * single writer WITHOUT waiting and answers false when another request
     * holds it; the caller does that task on its next turn instead.
     *
     * Housekeeping is the caller. It runs in a deferred tail on some
     * client's worker, so waiting out busy_timeout (1 s) would pin a worker
     * the pool of ~20 needs, to do work that is due again on the very next
     * request anyway. Skipping costs nothing; waiting costs the one resource
     * this host is short of.
     *
     * BEGIN IMMEDIATE takes the lock up front rather than on the first write
     * inside, so the answer is known before any of the work is done, and the
     * whole task commits once instead of taking and releasing the writer per
     * statement. The timeout is zeroed for that one attempt only: inside the
     * transaction the lock is already ours and nothing waits.
     *
     * The lock is database-wide - SQLite has exactly one writer - so this
     * says "somebody else is writing", never "somebody else is writing THIS
     * table". Must not be called inside another transaction.
     */
    public static function tryWrite(callable $fn): bool
    {
        $pdo = self::get();
        $pdo->setAttribute(PDO::ATTR_TIMEOUT, 0);
        try {
            $pdo->exec('BEGIN IMMEDIATE');
        } catch (PDOException $e) {
            if (!self::isLocked($e)) {
                throw $e;
            }
            // The one number that says the contention was real rather than
            // theoretical: somebody wanted the writer and did without it.
            Load::tick('db_skip');
            return false;
        } finally {
            $pdo->setAttribute(PDO::ATTR_TIMEOUT, self::BUSY_SEC);
        }
        try {
            $fn();
        } catch (Throwable $e) {
            // SQLite rolls back by itself on some faults, so a bare ROLLBACK
            // can throw "no transaction is active" over the real error.
            try {
                $pdo->exec('ROLLBACK');
            } catch (PDOException $ignored) {
            }
            throw $e;
        }
        $pdo->exec('COMMIT');
        return true;
    }

    /**
     * READ CURSORS MUST BE CLOSED BEFORE WRITING. A fetch that stops early -
     * fetchColumn(), fetch() - leaves the statement open, which keeps this
     * connection on a read snapshot. If another connection commits while that
     * snapshot is held, the next write here fails with SQLITE_BUSY IMMEDIATELY
     * (measured: 0.3 ms, however large busy_timeout is). The busy handler is
     * deliberately not called, because waiting cannot refresh a stale
     * snapshot - only ending the read can. So neither busy_timeout nor
     * retry() below can do anything about it, and a duel where both peers
     * commit constantly hits it on nearly every request. Every early fetch
     * is followed by closeCursor(); fetchAll() finishes the statement itself.
     *
     * Runs a write through a transient lock. WAL leaves exactly one writer,
     * so two requests writing at the same moment - both peers of a duel
     * starting at once - can still collide after busy_timeout is spent.
     * Losing that write means a dropped start or a dropped claim, i.e. a
     * broken duel, which is worth a few ms of backoff rather than the
     * 500 the caller would otherwise get. Read paths do not need this: in
     * WAL a reader never blocks and is never blocked.
     */
    public static function retry(callable $fn, int $tries = 3): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $fn();
            } catch (PDOException $e) {
                if ($attempt >= $tries || !self::isLocked($e)) {
                    throw $e;
                }
                // Jittered and growing: two writers that just collided must
                // not line up again on the retry.
                usleep(random_int(2000, 8000) * $attempt);
            }
        }
    }

    /**
     * Folds the write-ahead log back into the database file.
     *
     * SQLite does this by itself once the log passes wal_autocheckpoint
     * (1000 pages) and charges the whole cost - copying the pages, plus the
     * one fsync synchronous = NORMAL defers to exactly here - to whichever
     * write happens to cross the line. That write is routinely a player's:
     * eight players in duels put roughly 1500 pages an hour into the log
     * and the duel heartbeat is two writes in three of them. Draining in
     * the hourly tail instead spends the same cost after the response has
     * gone out, where nobody is waiting for it.
     *
     * PASSIVE does as much as it can without blocking anybody: a reader
     * still on an older snapshot simply leaves frames behind for the next
     * pass. The automatic checkpoint stays on as the backstop, so a tail
     * that never runs cannot let the log grow without bound.
     *
     * Costs less per page the fuller the log is, so draining more often
     * than this would buy nothing and pay the fixed cost more times.
     *
     * Answers how many pages it folded back. The frames stay in the log
     * until the next write restarts it, so a second drain with nothing
     * written in between reports the same pages over again, and a reader
     * still on an older snapshot makes it report fewer than the log holds.
     */
    public static function drainWal(): int
    {
        $st = self::get()->query('PRAGMA wal_checkpoint(PASSIVE)');
        if ($st === false) {
            return 0;
        }
        // busy, log frames, frames folded back.
        $row = $st->fetch(PDO::FETCH_NUM);
        $st->closeCursor();
        return is_array($row) ? max(0, (int)$row[2]) : 0;
    }

    // SQLITE_BUSY (5) and SQLITE_LOCKED (6) arrive as driver-specific codes;
    // the SQLSTATE is the generic HY000, so it cannot be matched on.
    private static function isLocked(PDOException $e): bool
    {
        $code = (int)($e->errorInfo[1] ?? 0);
        return $code === 5 || $code === 6;
    }

    /**
     * Versioned migration ladder on SQLite's user_version pragma.
     * Rules: never edit an existing step, only append a new
     * "if ($v < N)" block; each step must be safe on live data.
     */
    private static function migrate(PDO $pdo): void
    {
        $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
        if ($v >= self::SCHEMA_VERSION) {
            return;
        }
        // One transaction, user_version included: an interrupted ladder
        // leaves nothing half done for the next request to trip over.
        // VACUUM (step 31) cannot run inside one, so a file below that step,
        // a fresh one included, migrates bare.
        $tx = $v >= 31;
        if ($tx) {
            $pdo->exec('BEGIN IMMEDIATE');
            $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
        }
        if ($v < 1) {
            self::schemaV1($pdo);
            self::seed($pdo);
        }
        if ($v < 2) {
            self::schemaV2($pdo);
        }
        if ($v < 3) {
            $pdo->exec('ALTER TABLE players ADD COLUMN latency INTEGER');
        }
        if ($v < 4) {
            $pdo->exec('CREATE TABLE IF NOT EXISTS starts (
                a TEXT NOT NULL,
                b TEXT NOT NULL,
                start_pts INTEGER NOT NULL,
                created INTEGER NOT NULL,
                PRIMARY KEY (a, b)
            )');
        }
        if ($v < 5) {
            $pdo->exec('ALTER TABLE players ADD COLUMN name TEXT');
            $pdo->exec('CREATE TABLE IF NOT EXISTS friends (
                a TEXT NOT NULL,
                b TEXT NOT NULL,
                state TEXT NOT NULL,
                requester TEXT NOT NULL,
                created INTEGER NOT NULL,
                updated INTEGER NOT NULL,
                PRIMARY KEY (a, b)
            )');
        }
        if ($v < 6) {
            $pdo->exec('CREATE TABLE IF NOT EXISTS relay (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                pair TEXT NOT NULL,
                from_id TEXT NOT NULL,
                to_id TEXT NOT NULL,
                payload TEXT NOT NULL,
                created INTEGER NOT NULL
            )');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_relay_to ON relay (to_id, from_id, id)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_relay_pair ON relay (pair, created)');
        }
        if ($v < 7) {
            $pdo->exec('ALTER TABLE players ADD COLUMN accept_until INTEGER NOT NULL DEFAULT 0');
        }
        if ($v < 8) {
            $pdo->exec('ALTER TABLE players ADD COLUMN friend_ban_until INTEGER NOT NULL DEFAULT 0');
        }
        if ($v < 9) {
            $pdo->exec('CREATE TABLE IF NOT EXISTS conn (
                id TEXT PRIMARY KEY,
                peer TEXT,
                state TEXT NOT NULL,
                mode TEXT,
                updated INTEGER NOT NULL
            )');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_conn_mode ON conn (mode, updated)');
        }
        if ($v < 10) {
            // Last REAL traffic through the hub: only that holds a relay
            // slot, a client's claim cannot (see ConnTrack).
            $pdo->exec('ALTER TABLE conn ADD COLUMN relay_seen INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_conn_relay ON conn (relay_seen)');
        }
        if ($v < 11) {
            // Each of these backed a full scan on a per-heartbeat or
            // per-relayed-message path: cost per request must be flat in
            // the number of players, and it was linear.
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_players_seen ON players (last_seen)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_duels_seen ON duels (last_seen)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_signals_created ON signals (created)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_relay_created ON relay (created)');
            // Cached presence counters, see Presence::counts().
            $pdo->exec('CREATE TABLE IF NOT EXISTS stats (
                id INTEGER PRIMARY KEY CHECK (id = 1),
                online INTEGER NOT NULL,
                playing INTEGER NOT NULL,
                registered INTEGER NOT NULL,
                updated INTEGER NOT NULL
            )');
        }
        if ($v < 12) {
            // Peers now NAME the start they mean (see Starts). Keyed by
            // pair alone, a peer whose request landed after the moment it
            // was asking about silently got a DIFFERENT start; the epoch
            // makes the answer independent of when either peer asks.
            $pdo->exec('ALTER TABLE starts ADD COLUMN epoch INTEGER NOT NULL DEFAULT 0');
            $pdo->exec("ALTER TABLE starts ADD COLUMN reason TEXT NOT NULL DEFAULT 'first'");
            // debug is what the ADMIN asked for, debug_active is what the
            // client REPORTS it is actually doing. They are independent: a
            // client can enter debug mode on its own, and a freshly set
            // flag is not honoured until the client's next hello - seeing
            // both is how the admin knows it landed.
            $pdo->exec('ALTER TABLE players ADD COLUMN debug INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('ALTER TABLE players ADD COLUMN debug_active INTEGER NOT NULL DEFAULT 0');
        }
        if ($v < 13) {
            // Per-client relay send-rate guard (see RelayRate). The relay
            // table is drained on delivery, so the send rate cannot be read
            // off it; this keeps a running total per client plus the mark
            // to diff the per-slice increase against.
            $pdo->exec('CREATE TABLE IF NOT EXISTS relay_rate (
                id TEXT PRIMARY KEY,
                total INTEGER NOT NULL DEFAULT 0,
                mark_total INTEGER NOT NULL DEFAULT 0,
                mark_time INTEGER NOT NULL DEFAULT 0,
                blocked_until INTEGER NOT NULL DEFAULT 0
            )');
        }
        if ($v < 14) {
            // Per-minute load gauges for the admin dashboard (see Load).
            // Self-pruning: only the last few minutes are ever kept.
            $pdo->exec('CREATE TABLE IF NOT EXISTS loadmin (
                bucket TEXT NOT NULL,
                metric TEXT NOT NULL,
                value INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (bucket, metric)
            )');
        }
        if ($v < 15) {
            // Per-player stats backup (see Vault, api/backup.php): one opaque
            // client-defined blob per id, restorable on a new device.
            $pdo->exec('CREATE TABLE IF NOT EXISTS vault (
                id TEXT PRIMARY KEY,
                payload TEXT NOT NULL,
                updated INTEGER NOT NULL
            )');
        }
        if ($v < 16) {
            // Secret token (SHA-256 hash) that binds a backup to its owner:
            // minted on the first backup, required for restore and overwrite
            // (see Vault). Empty for any pre-token row, which the next backup
            // re-secures.
            $pdo->exec("ALTER TABLE vault ADD COLUMN token_hash TEXT NOT NULL DEFAULT ''");
        }
        if ($v < 17) {
            // Debug datasets (see Debug, debug/submit.php): a log/snapshot
            // bundle under a 4-digit pin, pruned after FOK_DEBUG_TTL.
            $pdo->exec('CREATE TABLE IF NOT EXISTS debug (
                pin TEXT PRIMARY KEY,
                payload TEXT NOT NULL,
                bytes INTEGER NOT NULL,
                created INTEGER NOT NULL
            )');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_debug_created ON debug (created)');
        }
        if ($v < 18) {
            // Host capability assessment (see Caps): probed once per release
            // and read from here afterwards, so no request pays for it.
            $pdo->exec('CREATE TABLE IF NOT EXISTS caps (
                id INTEGER PRIMARY KEY CHECK (id = 1),
                version TEXT NOT NULL,
                checked INTEGER NOT NULL,
                data TEXT NOT NULL
            )');
        }
        if ($v < 19) {
            // Per-player self-reported gameplay stats (see PStats,
            // api/stats.php): one cumulative-counter row per id, stored
            // monotonically. Kept apart from the opaque config backup (vault),
            // which is never parsed - these are PARSED, so they are queryable
            // and shown on the admin dashboard.
            $pdo->exec('CREATE TABLE IF NOT EXISTS pstats (
                id TEXT PRIMARY KEY,
                games INTEGER NOT NULL DEFAULT 0,
                levels INTEGER NOT NULL DEFAULT 0,
                best_level INTEGER NOT NULL DEFAULT 0,
                deaths INTEGER NOT NULL DEFAULT 0,
                duels INTEGER NOT NULL DEFAULT 0,
                duels_won INTEGER NOT NULL DEFAULT 0,
                play_seconds INTEGER NOT NULL DEFAULT 0,
                updated INTEGER NOT NULL DEFAULT 0
            )');
        }
        if ($v < 20) {
            // A score entry can mark that the run COMPLETED the game - cleared
            // the FINAL level - as opposed to merely reaching a level and dying
            // (see api/scores.php). The client asserts it: the server does not
            // know how many levels the game has, so it cannot derive completion
            // from the level number. Default 0 = not completed, for every
            // existing row and any submission that omits the flag.
            $pdo->exec('ALTER TABLE scores ADD COLUMN completed INTEGER NOT NULL DEFAULT 0');
        }
        if ($v < 21) {
            // A score may optionally record the device category it was played
            // on - pc, mobile, tv, console (see FOK_SCORE_PLATFORMS,
            // api/scores.php). Nullable: NULL means the client reported none.
            $pdo->exec('ALTER TABLE scores ADD COLUMN platform TEXT');
        }
        if ($v < 22) {
            // Per-id friend-request throttle state (see Friends::rateHit):
            // the last request time, the consecutive-request streak, and the
            // end of a burst cooldown. Kept on the player row next to
            // friend_ban_until, the heavier spam guard it complements.
            $pdo->exec('ALTER TABLE players ADD COLUMN friend_req_last INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('ALTER TABLE players ADD COLUMN friend_req_streak INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('ALTER TABLE players ADD COLUMN friend_req_cooldown_until INTEGER NOT NULL DEFAULT 0');
        }
        if ($v < 23) {
            // When the last burst cooldown was tripped (see Friends::rateHit).
            // A second burst within friend_rate_repeat_window of this marks a
            // persistent abuser and escalates from the short cooldown to the
            // long one. It outlives friend_req_streak, which resets after one
            // idle cooldown, so the window can straddle the first cooldown.
            $pdo->exec('ALTER TABLE players ADD COLUMN friend_req_last_trip INTEGER NOT NULL DEFAULT 0');
        }
        if ($v < 24) {
            // Server-authoritative item ownership (see Items, Ledger,
            // api/items.php). An item instance is ONE row here, so a
            // restored config backup can no longer grant it - ownership is
            // this row, not a client boolean. PK lookup, never a scan.
            $pdo->exec('CREATE TABLE IF NOT EXISTS items (
                uid TEXT PRIMARY KEY,
                item_id TEXT NOT NULL,
                owner TEXT NOT NULL,
                seq INTEGER NOT NULL DEFAULT 0,
                origin TEXT NOT NULL,
                minted INTEGER NOT NULL,
                frozen INTEGER NOT NULL DEFAULT 0
            )');
            $pdo->exec('CREATE INDEX IF NOT EXISTS items_owner ON items (owner)');
            // One match per duel connection, minted where play BEGINS (see
            // Starts). Per-client MAC secrets are stored in the clear - the
            // server recomputes tags with them - and NEVER exposed. A claim
            // binds to a match by its mid.
            $pdo->exec('CREATE TABLE IF NOT EXISTS matches (
                mid TEXT PRIMARY KEY,
                a TEXT NOT NULL,
                b TEXT NOT NULL,
                opened INTEGER NOT NULL,
                closed INTEGER NOT NULL DEFAULT 0,
                sec_a TEXT NOT NULL,
                sec_b TEXT NOT NULL
            )');
            $pdo->exec('CREATE INDEX IF NOT EXISTS matches_pair ON matches (a, b, opened)');
            // Append-only, hash-chained transfer ledger (see Ledger). Never
            // read to decide ownership - that is items - only for audit and
            // tamper-evidence. Truncatable via checkpoints, so it does not
            // grow without bound.
            $pdo->exec("CREATE TABLE IF NOT EXISTS ledger (
                n INTEGER PRIMARY KEY AUTOINCREMENT,
                kind TEXT NOT NULL,
                uid TEXT NOT NULL,
                from_id TEXT NOT NULL DEFAULT '',
                to_id TEXT NOT NULL DEFAULT '',
                mid TEXT NOT NULL DEFAULT '',
                tick INTEGER NOT NULL DEFAULT 0,
                at INTEGER NOT NULL,
                prev_hash TEXT NOT NULL,
                hash TEXT NOT NULL
            )");
            $pdo->exec('CREATE INDEX IF NOT EXISTS ledger_uid ON ledger (uid)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS ledger_match ON ledger (mid, uid, tick)');
            // Per-player claim tallies for statistical review (see the admin
            // items card). Bounded - three counters and a one-shot flag, no
            // growth. items_seeded guards the one-time legacy grandfathering.
            $pdo->exec('ALTER TABLE players ADD COLUMN claims_ok INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('ALTER TABLE players ADD COLUMN claims_untagged INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('ALTER TABLE players ADD COLUMN claims_disputed INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('ALTER TABLE players ADD COLUMN items_seeded INTEGER NOT NULL DEFAULT 0');
            // The pair's current open match hangs off the start row, so match
            // minting inherits the same epoch idempotence the start does: the
            // first peer of a begin mints and stamps it here, the second reads
            // it back, and an in-run halt carries it forward (see Starts).
            $pdo->exec("ALTER TABLE starts ADD COLUMN mid TEXT NOT NULL DEFAULT ''");
        }
        if ($v < 25) {
            // hello announces open lobbies hosted on the CALLER's address, so
            // that lookup is by (ip, last_seen) - a scan of every player row
            // on every hello otherwise.
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_players_ip_seen ON players (ip, last_seen)');
        }
        if ($v < 26) {
            // alert_load1 (an absolute load) became alert_load_per_core. A
            // stored row for the old key is read by nothing, and left behind
            // it would still be a saved value on a dashboard that no longer
            // shows it. Dropping it also means the new key starts with no row
            // at all, so every deployment picks up the new default.
            $pdo->exec("DELETE FROM settings WHERE key = 'alert_load1'");
        }
        if ($v < 27) {
            // Lobbies are announced to the caller's NETWORK rather than to
            // its exact address (see Util::ipNet): on IPv6 the host and the
            // joiner sitting on one LAN never share an address, so the old
            // lookup could not match them. Stored beside the ip because it
            // is what the lookup compares, and indexed for the same reason
            // idx_players_ip_seen was - which nothing reads any more.
            //
            // No backfill: announce only ever considers hosts seen within
            // the last FOK_ONLINE_WINDOW seconds, and every one of those has
            // been through touch(), which fills the column.
            $pdo->exec("ALTER TABLE players ADD COLUMN ipnet TEXT NOT NULL DEFAULT ''");
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_players_net_seen ON players (ipnet, last_seen)');
            $pdo->exec('DROP INDEX IF EXISTS idx_players_ip_seen');
            // tournament_create_cooldown drops from 300s to 10s, and the
            // cooldown is charged off the host's last create whatever became
            // of it - so backing out of a lobby and opening another one, the
            // ordinary thing to do, cost five minutes. A stored row would
            // shadow the new default in silence (settings_save writes every
            // key the card shows), so the row goes and every deployment
            // picks the default up.
            $pdo->exec("DELETE FROM settings WHERE key = 'tournament_create_cooldown'");
        }
        if ($v < 28) {
            // A dual-stack client reaches us over whichever family its
            // browser picked for that connection, and the two devices in one
            // room do not have to pick the same one - so a single ipnet on
            // the player row describes the caller, not the LINE the caller is
            // on, and the announce missed exactly the pair it exists for.
            // One row per family instead: at most a v4 and a v6 network per
            // player, each overwritten in place when the player moves, so the
            // table stays two rows per player and needs no reaping of its
            // own. Indexed by (net, seen) because the announce asks "who is
            // on one of MY networks", the same lookup idx_players_net_seen
            // served for one family.
            $pdo->exec('CREATE TABLE IF NOT EXISTS player_nets (
                id     TEXT    NOT NULL,
                family INTEGER NOT NULL,
                net    TEXT    NOT NULL,
                seen   INTEGER NOT NULL,
                PRIMARY KEY (id, family)
            )');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_player_nets_net ON player_nets (net, seen)');
        }
        if ($v < 29) {
            // Where a network came from. 'o' is a network the server SAW
            // this player arrive on; 'c' is one the client told us about
            // (see Presence::seenOn). A client can only ever learn its own
            // other-family address by asking a STUN server, so the second
            // family is a CLAIM and not evidence - it has to be marked as
            // such, because a claim may not displace what we saw ourselves.
            $pdo->exec("ALTER TABLE player_nets ADD COLUMN src TEXT NOT NULL DEFAULT 'o'");
        }
        if ($v < 31) {
            // The signal mailbox and the presence-counter cache moved to
            // shared memory (see Signals, Presence::counts). Neither held
            // anything worth keeping for longer than seconds - a mailbox
            // entry dies after signal_ttl and the cache after five - so
            // there is nothing to migrate, only the tables and their
            // indexes to reclaim. Dropping the index first is not required
            // (DROP TABLE takes its indexes with it); it is spelled out so
            // the reclaim is obvious to whoever reads this ladder later.
            $pdo->exec('DROP INDEX IF EXISTS idx_signals_created');
            $pdo->exec('DROP INDEX IF EXISTS idx_signals_to');
            $pdo->exec('DROP TABLE IF EXISTS signals');
            $pdo->exec('DROP TABLE IF EXISTS stats');
            // The pages those tables held are free now but still in the
            // file; VACUUM is the only way to hand them back, and it is
            // safe here because a migration step runs once, under the
            // single writer, before the request does any work of its own.
            $pdo->exec('VACUUM');
        }
        if ($v < 32) {
            // relay_max_duels drops from 9 to 4. The relay is deprecated (see
            // docs/DEPRECATED-relay.md) and each relayed player holds an FPM
            // worker for the whole duel, so nine pairs could ask for eighteen
            // of the ~20 this host serves - a fallback crowding out the
            // ordinary traffic it exists beside. Four pairs is eight workers,
            // which fits under the pool-wide hold budget (see Holds) with the
            // signal polls it shares that budget with. A stored row would
            // shadow the new default in silence (settings_save writes every
            // key the card shows), so the row goes and every deployment picks
            // the default up.
            $pdo->exec("DELETE FROM settings WHERE key = 'relay_max_duels'");
        }
        if ($v < 33) {
            // The relay's database transport is gone: the hub is APCu only
            // (see RelayStore), so these two tables no longer back anything.
            // Their content was ephemeral by definition - an undelivered
            // input and an approximate send count - so nothing is lost by
            // dropping them, and their indexes go with them. No VACUUM: they
            // hold a handful of rows between them, which is not worth
            // rewriting the whole file under the single writer for.
            $pdo->exec('DROP TABLE IF EXISTS relay');
            $pdo->exec('DROP TABLE IF EXISTS relay_rate');
            // relay_apcu chose between the two transports and now has no
            // second choice to make. The stored row would linger as a key no
            // release knows (config export/import rejects unknown keys), so
            // it goes with them.
            $pdo->exec("DELETE FROM settings WHERE key = 'relay_apcu'");
        }
        if ($v < 34) {
            // The per-minute load gauges moved onto the shared-memory counter
            // buffer every request total already rides (see Load::flush), so
            // this table backs nothing: it held at most the last three
            // minutes, and those minutes are in the counters table now.
            $pdo->exec('DROP TABLE IF EXISTS loadmin');
            // load_sample sampled the writes this table cost. There are no
            // writes left to sample, and a stored row would linger as a key
            // no release knows (config export/import rejects unknown keys).
            $pdo->exec("DELETE FROM settings WHERE key = 'load_sample'");
        }
        if ($v < 35) {
            // What the two player-removal paths left behind while they each
            // cleaned up a different half of a player (there is one path
            // now, Presence::forget). Nothing can reach these rows: a
            // friendship needs both sides to exist, and a network row is
            // rewritten by its owner's next hello. The friend on the
            // surviving side is not signalled - the mailbox is seconds deep
            // and this is a one-time catch-up - but a client reconciles its
            // list against friend.php on the next start, which is the path
            // an offline friend has always taken.
            $pdo->exec('DELETE FROM player_nets WHERE id NOT IN (SELECT id FROM players)');
            $pdo->exec('DELETE FROM friends WHERE a NOT IN (SELECT id FROM players)
                           OR b NOT IN (SELECT id FROM players)');
            // No VACUUM: this is a handful of rows on any real deployment,
            // and rewriting the whole file under the single writer is only
            // worth it when whole tables go (see step 31).
        }
        if ($v < 36) {
            // Counting invalid requests per IP took the single writer on
            // every rejected request - the exact traffic a flood is made of,
            // so the guard against it was also its amplifier. The count is a
            // monitor with a one-minute horizon, which is what shared memory
            // is for (see Util::noteInvalid).
            $pdo->exec('DROP TABLE IF EXISTS ipcount');
            // Alerts::raise asks "did this type fire recently" before every
            // row it writes, and the table had no index for it.
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_alerts_type_created
                            ON alerts (type, created)');
        }
        if ($v < 37) {
            // Who is talking to whom is liveness with a TTL of seconds, read
            // by two admin cards and the relay cap and by nothing else - and
            // it was written twice per signaling message and twice per duel
            // heartbeat, which made it the heaviest user of the one writer
            // the whole database shares. It lives in shared memory now (see
            // ConnTrack), so the table and both its indexes go.
            $pdo->exec('DROP TABLE IF EXISTS conn');
        }
        if ($v < 38) {
            // A quick-match seeker is a player waiting a few seconds, polling
            // once or twice a second, and every poll took the one writer the
            // whole database shares just to restamp its row - for a queue no
            // reader outlives. It lives in shared memory now (see
            // Matchmaking), so the table goes.
            $pdo->exec('DROP TABLE IF EXISTS mm_queue');
        }
        if ($v < 39) {
            // A freeze is a verdict on tampering, and the flag alone recorded
            // neither when it was reached nor which of the two paths reached
            // it - so the registry could say an instance was out of play but
            // not what an operator was looking at (see Items::freezeInTx).
            $pdo->exec('ALTER TABLE items ADD COLUMN frozen_at INTEGER NOT NULL DEFAULT 0');
            $pdo->exec("ALTER TABLE items ADD COLUMN frozen_why TEXT NOT NULL DEFAULT ''");
            // The alert raised at the freeze is the only other record of it,
            // so an instance already frozen takes its time and verdict from
            // that alert - for as long as one is still in the table.
            $pdo->exec("UPDATE items SET
                    frozen_at = COALESCE((SELECT a.created FROM alerts a
                        WHERE a.type IN ('item_tag_invalid', 'item_contradiction')
                          AND a.message LIKE '%uid ' || items.uid || ' %'
                        ORDER BY a.created LIMIT 1), 0),
                    frozen_why = COALESCE((SELECT CASE a.type
                            WHEN 'item_tag_invalid' THEN 'tag_invalid'
                            ELSE 'contradiction' END
                        FROM alerts a
                        WHERE a.type IN ('item_tag_invalid', 'item_contradiction')
                          AND a.message LIKE '%uid ' || items.uid || ' %'
                        ORDER BY a.created LIMIT 1), '')
                WHERE frozen = 1");
        }
        if ($v < 40) {
            // The start lead is one flat figure under start_lead_ms. A row
            // under any other lead key is one nothing reads, and it would
            // linger as a key no release knows (config export/import
            // rejects unknown keys).
            $pdo->exec("DELETE FROM settings WHERE key = 'start_lead_min_ms'");
        }
        if ($v < 41) {
            // The networks a player is seen on ride in the presence entry
            // in shared memory (see Presence::seenOn); nothing reads the
            // table.
            $pdo->exec('DROP TABLE IF EXISTS player_nets');
        }
        if ($v < 42) {
            // A tampering verdict is an EVENT, not a property of the
            // instance it froze: resolving one clears frozen_why and may
            // drop the row outright, so an instance cannot be the record of
            // what was found on it. The per-player tally could say a finding
            // existed and nothing could say which. This is where a finding
            // lives now, and it outlives both the resolve and the instance.
            $pdo->exec('CREATE TABLE IF NOT EXISTS item_disputes (
                id INTEGER PRIMARY KEY,
                uid TEXT NOT NULL,
                player TEXT NOT NULL,
                why TEXT NOT NULL,
                mid TEXT NOT NULL,
                tick INTEGER NOT NULL,
                created INTEGER NOT NULL,
                seen INTEGER NOT NULL DEFAULT 0
            )');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_disputes_player
                        ON item_disputes (player, seen)');
            // How many of this player's disputes an operator has reviewed.
            // The tally beside it is the forensic record and never moves
            // backwards; this is what takes a reviewed player off the queue
            // without destroying what was found (the alerts model: seen,
            // never deleted). It also covers findings raised BEFORE this
            // step, which have no row here and never will.
            $pdo->exec('ALTER TABLE players ADD COLUMN claims_disputed_seen INTEGER NOT NULL DEFAULT 0');
        }
        if ($v < 43) {
            // Self-reported per-player gameplay stats. The table's only
            // writer was the POST in api/stats.php and no client ever sent
            // one, so it has always been empty; cross-device progress
            // travels through the config vault (backup.php) instead.
            $pdo->exec('DROP TABLE IF EXISTS pstats');
        }
        if ($v < 44) {
            // Events: a room an operator opens, entered by scanning a code.
            // Rows, not shared memory, because an event outlives every
            // request that touches it and its results are kept - the live
            // reads run out of APCu on top of these (see Events).
            $pdo->exec("CREATE TABLE IF NOT EXISTS events (
                eid TEXT PRIMARY KEY,
                name TEXT NOT NULL,
                descr TEXT NOT NULL DEFAULT '',
                organizer TEXT,
                ekey TEXT NOT NULL,
                secret TEXT NOT NULL,
                closed INTEGER NOT NULL DEFAULT 0,
                starts INTEGER,
                ends INTEGER,
                mode TEXT NOT NULL DEFAULT 'upcoming',
                ach_name TEXT,
                ach_desc TEXT,
                ach_icon TEXT,
                created INTEGER NOT NULL,
                ended_at INTEGER
            )");
            // The whole roster. state is pending|member|banned; a declined
            // or removed row is DELETED, so the person may scan again.
            $pdo->exec('CREATE TABLE IF NOT EXISTS event_members (
                eid TEXT NOT NULL,
                id TEXT NOT NULL,
                state TEXT NOT NULL,
                asked INTEGER NOT NULL,
                joined INTEGER,
                via TEXT NOT NULL,
                PRIMARY KEY (eid, id)
            )');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_event_members_id
                        ON event_members (id)');
            // What a finished tournament leaves behind on its event. The
            // ids are kept even when the player is gone: a missing name is
            // a real answer, and this is the only record of the evening.
            $pdo->exec('CREATE TABLE IF NOT EXISTS event_results (
                id INTEGER PRIMARY KEY,
                eid TEXT NOT NULL,
                tid TEXT NOT NULL,
                host TEXT NOT NULL,
                started INTEGER NOT NULL,
                finished INTEGER NOT NULL,
                seats INTEGER NOT NULL,
                played INTEGER NOT NULL,
                podium TEXT NOT NULL,
                standings TEXT NOT NULL
            )');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_event_results_eid
                        ON event_results (eid, finished)');
        }
        if ($v < 45) {
            // The event monitor: a screen somebody puts on a TV, which shows
            // the event and then spectates its tournament without ever
            // joining one. Whether an event offers one at all is the
            // operator's choice, and a RESERVED monitor holds the single
            // slot whether or not it is switched on - a TV that is off for
            // an hour must still have its place when it comes back.
            $pdo->exec('ALTER TABLE events ADD COLUMN monitor_allowed INTEGER NOT NULL DEFAULT 1');
            $pdo->exec('ALTER TABLE events ADD COLUMN monitor TEXT');
        }
        // 46 is a retired step: it repaired printed event keys of the
        // wrong length on the two installs that ran 1.10.x, and no
        // database made since holds one. The number stays reserved.
        if ($v < 47) {
            // The minute buckets are a small part of the counters table and
            // the only rows the hourly prune deletes, but a twelve-digit
            // stamp sorts in among the ten-digit hours of its own day, so
            // without an index of their own finding them means walking the
            // whole month of hours under the single writer. This partial
            // index holds just the minute rows; the prune and the Live tab's
            // minute reads walk them alone. A query reaches it only through
            // the same length(bucket) = 12 term, verbatim - a GLOB on its
            // own still walks the primary key.
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_counters_minute
                            ON counters (bucket) WHERE length(bucket) = 12');
        }
        if ($v < 48) {
            // A score submit first asks how many rows this player wrote in
            // the last window (see api/scores.php), and scores is the one
            // table nothing prunes: without an index that count walks all
            // of it, on every submit, for as long as the server lives.
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_scores_player_created
                            ON scores (player_id, created)');
        }
        if ($v < 49) {
            // The identity binding (see Ident): the SHA-256 of the token
            // that proves an id, the moment it was bound and from where.
            // Its own table because the token is PROPERTY, not presence:
            // Presence::forget drops the players row and keeps what the
            // player owns, and the binding belongs with those. bound_ip is
            // '' for a row copied from the vault (below).
            $pdo->exec("CREATE TABLE IF NOT EXISTS ident (
                id TEXT PRIMARY KEY,
                tok_hash TEXT NOT NULL,
                bound_at INTEGER NOT NULL,
                bound_ip TEXT NOT NULL DEFAULT ''
            )");
            self::adoptVault($pdo);
        }
        if ($v < 50) {
            // TURN (see Turn): one row per credential minted, the moment
            // and the id. The cap counts them over a rolling window and
            // the hourly reaping drops what fell out of it, so the table
            // holds at most the cap's worth. Indexed on the moment: every
            // ask counts the window.
            $pdo->exec("CREATE TABLE IF NOT EXISTS turn_mints (
                at INTEGER NOT NULL,
                id TEXT NOT NULL
            )");
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_turn_mints_at ON turn_mints (at)');
        }
        if ($v < 51) {
            // The client's own version and platform, as its hello last
            // named them (see Clients): what the operator reads the spread
            // of builds off once the game is installed from a store.
            $pdo->exec('ALTER TABLE players ADD COLUMN client TEXT');
            $pdo->exec('ALTER TABLE players ADD COLUMN platform TEXT');
        }
        if ($v < 52) {
            // Moderation (see Friends): who blocked whom, and what was
            // reported to the operator. A block is one row per direction;
            // a report keeps the name the peer had at the time, because
            // the name is often what was reported.
            $pdo->exec('CREATE TABLE IF NOT EXISTS blocks (
                id TEXT NOT NULL,
                peer TEXT NOT NULL,
                created INTEGER NOT NULL,
                PRIMARY KEY (id, peer)
            )');
            $pdo->exec('CREATE TABLE IF NOT EXISTS reports (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reporter TEXT NOT NULL,
                target TEXT NOT NULL,
                name TEXT,
                reason TEXT NOT NULL,
                created INTEGER NOT NULL
            )');
        }
        if ($v < 53) {
            // The HTTP relay is not deployed, so nothing raises its two
            // alert types; the rows they left would stay on the Alerts
            // card, an unseen one for ever.
            $pdo->exec("DELETE FROM alerts WHERE type IN ('relay', 'relay-used')");
        }
        if ($v < 54) {
            // Columns nothing writes or reads.
            $pdo->exec('DROP INDEX IF EXISTS idx_players_net_seen');
            $pdo->exec('ALTER TABLE players DROP COLUMN ipnet');
            $pdo->exec('ALTER TABLE players DROP COLUMN accept_until');
            $pdo->exec('ALTER TABLE vault DROP COLUMN token_hash');
            $pdo->exec('ALTER TABLE matches DROP COLUMN closed');
        }
        if ($v < 55) {
            // The player who has not asked for the match's start yet, ''
            // once both have (see Items::joinMatch).
            $pdo->exec("ALTER TABLE matches ADD COLUMN waits TEXT NOT NULL DEFAULT ''");
        }
        if ($v < 56) {
            $pdo->exec('ALTER TABLE players DROP COLUMN items_seeded');
        }
        // Only ever written when a step actually ran: this is a WRITE, and
        // every request goes through here - including the long polls that
        // must not touch the single SQLite writer while they idle.
        if ($v < self::SCHEMA_VERSION) {
            $pdo->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
            // The one trace a deploy leaves in the log: which request found an
            // old database and migrated it. Plain error_log, not Alerts - that
            // would require Db back into Db while it is still opening.
            error_log("FOK schema: migrated $v -> " . self::SCHEMA_VERSION);
        }
        if ($tx) {
            $pdo->exec('COMMIT');
        }
    }

    /**
     * Schema 49: every enrolled vault token becomes an identity binding.
     * The vault minted the same 128-bit token the identity reuses, and the
     * client already holds it - so a player who ever backed up is bound
     * before the release answers its first request, with no window in
     * which a stranger could bind the id first. Idempotent: a row already
     * bound is left alone, whatever the vault says.
     * @return int rows copied
     */
    public static function adoptVault(PDO $pdo): int
    {
        return $pdo->exec(
            "INSERT OR IGNORE INTO ident (id, tok_hash, bound_at, bound_ip)
             SELECT id, token_hash, updated, '' FROM vault WHERE token_hash != ''"
        );
    }

    // A database commissioned from scratch starts with the same default
    // entry the FOK-snake local top 10 ships with, but with 82 points.
    private static function seed(PDO $pdo): void
    {
        if ((int)$pdo->query('SELECT COUNT(*) FROM scores')->fetchColumn() > 0) {
            return;
        }
        $pdo->prepare(
            'INSERT INTO scores (player_id, name, score, level, diff, color, shop_items, validated, created)
             VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)'
        )->execute(['00000000', 'SNAKE PLISSKEN', 82, 1, 1, 0, '{}', gmmktime(0, 0, 0, 11, 26, 1997)]);
    }

    private static function schemaV2(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value INTEGER NOT NULL
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS alerts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            type TEXT NOT NULL,
            message TEXT NOT NULL,
            created INTEGER NOT NULL,
            seen INTEGER NOT NULL DEFAULT 0
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS ipcount (
            ip TEXT NOT NULL,
            bucket TEXT NOT NULL,
            value INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (ip, bucket)
        )');
    }

    private static function schemaV1(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS players (
            id TEXT PRIMARY KEY,
            ip TEXT NOT NULL,
            first_seen INTEGER NOT NULL,
            last_seen INTEGER NOT NULL,
            hello_count INTEGER NOT NULL DEFAULT 0
        )');
        $pdo->exec("CREATE TABLE IF NOT EXISTS scores (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            player_id TEXT NOT NULL,
            name TEXT NOT NULL,
            score INTEGER NOT NULL,
            level INTEGER NOT NULL,
            diff INTEGER NOT NULL DEFAULT 1,
            color INTEGER NOT NULL DEFAULT 0,
            shop_items TEXT NOT NULL DEFAULT '{}',
            seed INTEGER,
            inputs TEXT,
            validated INTEGER NOT NULL DEFAULT 0,
            created INTEGER NOT NULL
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_scores_rank ON scores (score DESC, created ASC)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS signals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            from_id TEXT NOT NULL,
            to_id TEXT NOT NULL,
            type TEXT NOT NULL,
            payload TEXT NOT NULL,
            created INTEGER NOT NULL
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_signals_to ON signals (to_id, id)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS duels (
            a TEXT NOT NULL,
            b TEXT NOT NULL,
            started INTEGER NOT NULL,
            last_seen INTEGER NOT NULL,
            PRIMARY KEY (a, b)
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS mm_queue (
            id TEXT PRIMARY KEY,
            since INTEGER NOT NULL,
            last_poll INTEGER NOT NULL,
            matched_with TEXT,
            role TEXT
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS counters (
            bucket TEXT NOT NULL,
            metric TEXT NOT NULL,
            value INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (bucket, metric)
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS admin_fails (
            ip TEXT PRIMARY KEY,
            fails INTEGER NOT NULL DEFAULT 0,
            locked_until INTEGER NOT NULL DEFAULT 0
        )');
    }
}
