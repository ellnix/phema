/* Multi-line, comments, odd quoting and case. */
CREATE   TABLE [odd table] (
    `the id`   INTEGER PRIMARY KEY,   -- no AUTOINCREMENT
    "a ""quoted"" one"  VARCHAR NOT NULL DEFAULT 'x, y) ''z''',
    n INT DEFAULT 5,
    big BIGINT NOT NULL DEFAULT -3,
    flag TINYINT(1) DEFAULT 0,
    made DATETIME DEFAULT (datetime('now', 'localtime')),
    n2 smallint,
    UNIQUE (n, big)
);
CREATE TABLE plain (id integer primary key autoincrement not null, at date, t time, raw blob default x'ab', f float, d double);
CREATE TABLE composite (a integer not null, b varchar not null, primary key (b, a));
CREATE TABLE child (
    x integer,
    y varchar,
    parent integer references child (rowid_id),
    rowid_id integer not null unique,
    FOREIGN KEY (y, x) REFERENCES composite ON UPDATE SET NULL ON DELETE NO ACTION
);
