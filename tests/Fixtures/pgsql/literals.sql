-- Values that the session settings of pg_dump and of the reader decide how to write,
-- and strings that look like something else.
create table t (
    d date default '2020-01-02',
    at timestamptz default '2020-01-02 03:04:05.5+02',
    f double precision default '0.1234567890123456',
    slash text default 'q\z',
    quote text default 'it''s; "x" ?',
    emoji text default 'Zürich — 東京 😀',
    lines text default 'first

-- second',
    bytes bytea default 'abc',
    call text default 'now()',
    nothing text default 'NULL',
    negative integer default '-5',
    big bigint default '9223372036854775807',
    joined text generated always as ('a\b' || 'c') stored,
    choice varchar(255) check (choice in ('x', 'z'))
);
