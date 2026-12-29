-- problem: check:posts.1
-- problem: check:posts.positive
-- problem: check:posts.4
-- problem: check:posts.positive#2
create table posts (
    a integer not null check (a > 0),
    b integer not null constraint positive check (b > 0),
    s varchar not null check ("s" in ('a', 'b')),
    check (a < b),
    constraint positive check (a <> b)
);
