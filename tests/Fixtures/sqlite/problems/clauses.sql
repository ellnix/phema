-- problem: option:t.deferrable
create table t (id integer primary key autoincrement not null, p integer references t (id) not deferrable);
