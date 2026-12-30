-- problem: option:t.stored.storage
-- problem: option:t.squeezed.compression
-- problem: option:t.counted.statistics
-- problem: column:t.shared
-- problem: column:u.more
-- problem: option:u.id.sequence
-- problem: option:v.id.sequence
-- problem: sequence:numbers
create sequence numbers;
create table t (
    stored text,
    squeezed text compression pglz,
    counted int,
    shared int default nextval('numbers')
);
alter table t alter stored set storage external;
alter table t alter counted set statistics 10;
create table u (id serial primary key, more int default nextval('u_id_seq'));
create table v (id int generated always as identity (start with 100) primary key);
