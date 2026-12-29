-- problem: index:t.partial
-- problem: index:t.expression
-- problem: index:t.descending
-- problem: index:t.collated
-- problem: index:t.sqlite_autoindex_t_1
-- problem: primary:down
create table t (a integer not null, b varchar not null, unique (a desc));
create index partial on t (a) where a > 1;
create index expression on t (lower(b));
create index descending on t (a desc);
create index collated on t (b collate nocase);
create table down (id integer not null primary key desc);
