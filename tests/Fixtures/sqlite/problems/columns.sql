-- problem: column:t.sized
-- problem: column:t.data
-- problem: column:t.untyped
-- problem: column:t.slash
-- problem: column:int_key.id
create table t (sized varchar(100) not null, data data not null, untyped, slash varchar not null check ("slash" in ('a\b')));
create table int_key (id int not null primary key);
