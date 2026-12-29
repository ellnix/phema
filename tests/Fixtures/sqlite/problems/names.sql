-- problem: table:a.b
-- problem: column:t.x,y
-- problem: index:t.i.j
create table "a.b" (id integer);
create table t ("x,y" integer);
create index "i.j" on t ("x,y");
