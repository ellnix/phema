-- problem: option:strict_one.strict
-- problem: option:no_rowid.without_rowid
-- problem: option:conflicting.conflict
-- problem: option:later.deferrable
-- problem: option:later.initially
-- problem: option:matching.match
create table strict_one (a integer not null) strict;
create table no_rowid (a varchar not null, primary key (a)) without rowid;
create table conflicting (a integer not null on conflict ignore);
create table later (id integer primary key autoincrement not null, p integer references later (id) deferrable initially deferred);
create table matching (id integer primary key autoincrement not null, p integer, foreign key (p) references matching (id) match full);
