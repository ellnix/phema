-- problem: foreign:child.parent_id>main.parent
-- problem: foreign:child.other_id>missing.id
create table parent (id integer);
create table child (parent_id integer references parent, other_id integer references missing (id));
