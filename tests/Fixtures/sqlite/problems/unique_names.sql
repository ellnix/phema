-- Two inline constraints for which Laravel has one name.
-- problem: index:t.sqlite_autoindex_t_2
create table t (a_b integer not null, a integer not null, b integer not null, unique (a_b), unique (a, b));
-- A name that differs only in case is taken too.
-- problem: index:u.sqlite_autoindex_u_1
create table u (a integer not null unique);
create table v (x integer not null);
create index "U_A_UNIQUE" on v (x);
