-- problem: check:t.1
-- problem: check:t.2
-- problem: column:t.x"y
create table t (a varchar not null check ("a" like ('x')), s varchar not null check ("s" in ('a', 1)), "x""y" varchar not null check ("x""y" in ('a')));
