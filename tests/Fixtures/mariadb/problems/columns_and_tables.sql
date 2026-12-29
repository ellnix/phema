-- problem: check:checked.positive
-- problem: column:odd.bits
-- problem: column:odd.large
-- problem: column:odd.filled
-- problem: column:odd.rounded
-- problem: column:odd.choice
-- problem: column:odd.slashed
-- problem: column:odd.squeezed
-- problem: column:outside.id
-- problem: option:compact.row_format
-- problem: partition:parted
-- problem: check:periods.p
-- problem: option:versioned.system_versioning
create table checked (id int, constraint positive check (id > 0));
create table odd (
    bits bit(8),
    large longblob,
    filled int zerofill,
    rounded float(8,2),
    choice enum('a','😀'),
    slashed enum('a\\b'),
    squeezed varchar(100) compressed
);
create table outside (id int auto_increment, a int, b int, primary key (a, b), key (id));
create table compact (id int) row_format=compact;
create table parted (id int primary key) partition by hash(id) partitions 2;
create table periods (id int, s date, e date, period for p(s, e));
create table versioned (id int primary key) with system versioning;
