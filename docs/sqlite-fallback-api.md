# Reading fallback snapshots in DreamMaker

Use the distributed `<server_id>.sqlite` file directly on the game server. The examples use BYOND's native `/database` and `/database/query` ([DM reference](https://www.byond.com/docs/ref/#/database)). Only ckey, computer ID, and **IPv4** are used to identify players. No player ID is needed.

## Database helper

This helper passes values through the query's `?` arguments; never interpolate player data into SQL. It returns a list of associative row lists. An empty list means no match; an exception means the fallback is unavailable.

```dm
/proc/fallback_rows(database/db, sql, list/parameters = null)
    var/list/query_args = list(sql)
    if(parameters)
        query_args.Add(parameters)
    var/database/query/query = new(arglist(query_args))
    if(!query.Execute(db))
        query.Close()
        throw "Fallback SQLite query failed"
    var/list/rows = list()
    while(query.NextRow())
        rows += list(query.GetRowData())
    if(query.Error())
        query.Close()
        throw "Fallback SQLite read failed"
    query.Close()
    return rows
```

Keep the distributed file read-only through filesystem permissions. Native `/database/Open()` has no read-only flag; `query_only` additionally prevents writes on this connection. Use a configured local path, check metadata, and keep one connection for the entire lookup:

```dm
/proc/fallback_open(path, expected_server, expected_group, max_age_seconds = 900)
    if(!fexists(path))
        throw "Fallback file missing"
    var/database/db = new(path)
    try
        if(db.Error())
            throw "Fallback file could not be opened"
        fallback_rows(db, "PRAGMA query_only = ON")
        fallback_rows(db, "BEGIN")
        var/list/rows = fallback_rows(db, {"
            SELECT schema_version, server_id, server_group_id,
                   strftime('%s', 'now') - strftime('%s', snapshot_at) AS age_seconds
            FROM export_metadata
        "})
        if(rows.len != 1)
            throw "Invalid fallback metadata"
        var/list/meta = rows[1]
        if(meta["schema_version"] != 1 || meta["server_id"] != expected_server)
            throw "Wrong fallback schema or server"
        if(meta["server_group_id"] != expected_group)
            throw "Wrong fallback server group"
        var/age = meta["age_seconds"]
        if(isnull(age) || age < 0 || age > max_age_seconds)
            throw "Fallback snapshot age rejected"
    catch(var/error)
        db.Close()
        throw error
    return db
```

`expected_group` may be null; obtain it from game-server configuration. The 900-second age limit is an example policy: choose how long an outage should permit fallback use. Snapshots normally refresh every five minutes. New bans, removals, and membership changes remain unknown until a newer file arrives.

Always close `db` after the operation, including on exceptions; closing ends its read transaction. Reopen for the next lookup to see atomic file replacements. The distributor should replace files atomically rather than overwrite an open file in place.

## Check a ban

Pass a key/ckey, text computer ID, and canonical dotted-decimal IPv4 address (for example, `client.address`). Missing values are null or empty text. Keep computer IDs as text throughout; converting to a number loses leading zeros. For addresses from other sources, validate four decimal octets in `0..255` and normalize their spelling first.

```dm
/proc/fallback_check_ban(database/db, player_key, comp_id, ip)
    var/player_ckey = player_key ? ckey(player_key) : null
    if(!isnull(comp_id) && !istext(comp_id))
        throw "Computer ID must be text"
    comp_id = length(comp_id) ? comp_id : null
    ip = length(ip) ? ip : null
    if(!player_ckey && isnull(comp_id) && isnull(ip))
        throw "At least one ban identifier is required"
    var/list/rows = fallback_rows(db, {"
        SELECT CAST(b.id AS TEXT) AS id, b.reason, b.requires_appeal,
               b.expires_at, b.admin_ckey, b.admin_alias
        FROM bans AS b
        WHERE (b.expires_at IS NULL OR b.expires_at > datetime('now'))
          AND EXISTS (
            SELECT 1 FROM ban_details AS d
            WHERE d.ban_id = b.id
              AND (d.ckey = ? OR d.comp_id = ? OR d.ip = ?)
          )
        ORDER BY b.id DESC LIMIT 1
    "}, list(player_ckey, comp_id, ip))
    if(!rows.len)
        return null
    var/list/ban = rows[1]
    ban["requires_appeal"] = !!ban["requires_appeal"]
    return ban
```

Identifiers match with **OR**, and the highest matching ban ID wins. Null parameters cannot match. Do not match against the resolved `ban_details.player_ckey`: it is separate reference data. IPv4 comparisons are exact; a stored non-host prefix such as `192.0.2.1/24` does not match a host merely because it contains it.

Expiry is checked against current UTC inside SQLite, including during an outage. A null expiry means permanent. Scope is already filtered for this server, its group, and global bans; do not filter again by `server_id`. Bans without surviving details cannot match.

## Details and ban listing

Fetch all surviving details for a matched ban, not just the detail that matched:

```dm
/proc/fallback_ban_details(database/db, ban_id)
    return fallback_rows(db, {"
        SELECT CAST(id AS TEXT) AS id, ckey, comp_id, ip,
               created_at, updated_at, player_ckey
        FROM ban_details WHERE ban_id = ? ORDER BY id
    "}, list(ban_id))
```

For a simple page of currently eligible bans:

```dm
/proc/fallback_list_bans(database/db, page = 1, page_size = 15)
    page = max(1, round(page))
    page_size = max(1, min(100, round(page_size)))
    return fallback_rows(db, {"
        SELECT CAST(id AS TEXT) AS id, reason, requires_appeal,
               expires_at, admin_ckey, admin_alias
        FROM bans
        WHERE expires_at IS NULL OR expires_at > datetime('now')
        ORDER BY id DESC LIMIT ? OFFSET ?
    "}, list(page_size, (page - 1) * page_size))
```

Ban/detail IDs are cast to text to avoid DM numeric precision loss; pass them back as text. Listing cannot recover removed/expired history or deleted details. The first surviving detail is not necessarily the original. Admin ckey/alias are available; full admin, round, and player records are not exported.

## Mentor and HoS membership

Look up both flags using the canonical ckey only. These membership lists are global.

```dm
/proc/fallback_membership(database/db, player_key)
    var/player_ckey = ckey(player_key)
    if(!length(player_ckey))
        throw "Player ckey is required"
    var/list/rows = fallback_rows(db, {"
        SELECT EXISTS (
            SELECT 1 FROM player_mentors WHERE player_ckey = ?
        ) AS is_mentor, EXISTS (
            SELECT 1 FROM player_hos WHERE player_ckey = ?
        ) AS is_hos
    "}, list(player_ckey, player_ckey))
    var/list/flags = rows[1]
    flags["is_mentor"] = !!flags["is_mentor"]
    flags["is_hos"] = !!flags["is_hos"]
    return flags
```

False means absent from that list at snapshot time, not that the player does not exist. A query/file error must remain distinguishable from a negative ban or membership result.

## Fallback table schemas (version 1)

These are the exported SQLite definitions, including indexes. Timestamps are UTC text in `YYYY-MM-DD HH:MM:SS` format; columns without `NOT NULL` permit nulls. Metadata contains one row. Source player IDs remain in the file as reference values; the DM lookups above do not require them.

```sql
CREATE TABLE bans (
    id INTEGER PRIMARY KEY, round_id INTEGER, game_admin_id INTEGER, server_id TEXT, server_group INTEGER,
    reason TEXT NOT NULL, requires_appeal INTEGER NOT NULL CHECK (requires_appeal IN (0, 1)),
    expires_at TEXT, created_at TEXT, updated_at TEXT, admin_ckey TEXT, admin_alias TEXT
);
CREATE TABLE ban_details (
    id INTEGER PRIMARY KEY, ban_id INTEGER NOT NULL REFERENCES bans(id), ckey TEXT, comp_id TEXT,
    ip TEXT, player_id INTEGER, created_at TEXT, updated_at TEXT, player_ckey TEXT
);
CREATE INDEX ban_details_ban_id ON ban_details(ban_id);
CREATE INDEX ban_details_ckey ON ban_details(ckey);
CREATE INDEX ban_details_comp_id ON ban_details(comp_id);
CREATE INDEX ban_details_player_id ON ban_details(player_id);
CREATE INDEX ban_details_ip ON ban_details(ip);
CREATE TABLE player_mentors (
    id INTEGER PRIMARY KEY, player_id INTEGER NOT NULL UNIQUE, created_at TEXT, updated_at TEXT, player_ckey TEXT NOT NULL
);
CREATE INDEX player_mentors_player_ckey ON player_mentors(player_ckey);
CREATE TABLE player_hos (
    id INTEGER PRIMARY KEY, player_id INTEGER NOT NULL UNIQUE, created_at TEXT, updated_at TEXT, player_ckey TEXT NOT NULL
);
CREATE INDEX player_hos_player_ckey ON player_hos(player_ckey);
CREATE TABLE export_metadata (
    schema_version INTEGER NOT NULL CHECK (schema_version = 1), server_id TEXT NOT NULL,
    server_group_id INTEGER, snapshot_at TEXT NOT NULL
);
```
