-- problem: index:t.sqlite_autoindex_t_1
create table t (a integer not null unique);
create table other (b integer not null);
create index t_a_unique on other (b);
