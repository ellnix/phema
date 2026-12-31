-- problem: column:dates.zero
-- problem: column:dates.part
-- problem: column:empty_lengths.v
-- problem: column:empty_lengths.b
-- problem: column:empty_lengths.vb
-- problem: option:linked.connection
-- problem: option:merged.engine
-- problem: option:merged.insert_method
-- problem: option:merged.union
-- problem: column:bytes.a
-- problem: column:bytes.b
-- problem: column:hidden_marks.a
-- problem: check:old_json.c
-- problem: column:periods.s
-- problem: column:periods.e
-- problem: option:periods.system_versioning
-- problem: column:optioned.id
-- problem: index:optioned.k
-- problem: option:optioned.baz
-- problem: column:odd.zero
-- problem: column:odd.marks
-- problem: column:odd.drawn
-- problem: column:odd.computed
-- problem: column:counted.id
-- problem: check:twice.a
-- problem: check:twice.ten
-- problem: check:booked.during
-- problem: option:legacy.pack_keys
-- problem: option:legacy.transactional
create table odd (zero int comment '0', marks set('a', '😀'), drawn varchar(20) default (concat('😀', 'x')), computed varchar(20) as (concat('😀', 'y')));
create table counted (id int auto_increment, other int, primary key (other, id), key (id));
create table twice (a int check (a > 0), constraint ten check (a < 10));
create table booked (room int, s date, e date, period for during (s, e), unique (room, during without overlaps));
create table legacy (id int) engine=aria pack_keys=1 transactional=0;
create table empty_lengths (v varchar(0), b binary(0), vb varbinary(0), ok char(0));
create table part (i int) engine=myisam;
create table merged (i int) engine=merge union=(part) insert_method=last;
create table bytes (
    a varchar(20) default (concat(_utf8mb4'é', 'x')),
    b varchar(20) default (concat(_latin1 x'e9', 'x'))
);
create table hidden_marks (a varchar(9) not null default 'a?');
create table old_json (c longtext character set latin1 check (json_valid(c)));
create table periods (id int, s timestamp(6) generated always as row start, e timestamp(6) generated always as row end, period for system_time (s, e)) with system versioning;
set session sql_mode = 'IGNORE_BAD_TABLE_OPTIONS';
create table optioned (id int `foo`=1, b int, key k (b) `bar`=2) `baz`=3;
-- MariaDB 12 knows CONNECTION only for engines that connect somewhere. Elsewhere it is
-- refused, or in this mode kept as an unknown option, which older servers keep as their own.
create table linked (id int) connection='mysql://elsewhere';
set session sql_mode = '';
create table dates (zero date default '0000-00-00', part datetime default '2020-00-10 00:00:00');
set session sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE';
