-- problem: check:t.2
create table t (s varchar not null check ("s" in ('a', 'b')) check ("s" in ('b', 'c')));
