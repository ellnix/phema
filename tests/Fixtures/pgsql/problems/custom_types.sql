-- A column of a custom type is named along with its type; its index needs no word of its own.
-- problem: type:mood
-- problem: type:word64
-- problem: column:t.m
-- problem: column:t.w
create type mood as enum ('sad', 'happy');
create domain word64 as varchar(64);
create table t (id int primary key, m mood, w word64);
create index t_m_index on t (m, id);
