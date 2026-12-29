-- A key that is no integer keeps its order and collation in an index of its own.
-- problem: primary:text_down
create table text_down (id varchar primary key desc);
-- problem: primary:text_collated
create table text_collated (id varchar, primary key (id collate nocase));
