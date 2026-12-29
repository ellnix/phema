-- problem: check:t.1
-- problem: column:t.x"y
create table t (a varchar not null check ("a" like ('x')), "x""y" varchar not null check ("x""y" in ('a')));
