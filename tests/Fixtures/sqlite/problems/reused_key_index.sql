-- The primary key reuses the index of UNIQUE, so no pragma shows that it is descending.
-- problem: primary:t
create table t (id integer unique primary key desc);
