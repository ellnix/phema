-- problem: column:empty_lengths.v
-- problem: column:empty_lengths.b
-- problem: column:empty_lengths.vb
-- problem: option:linked.connection
-- problem: option:merged.engine
-- problem: option:merged.insert_method
-- problem: option:merged.union
-- problem: option:extended.autoextend_size
-- problem: column:bytes.a
-- problem: column:bytes.b
-- problem: column:charsets.g
-- problem: column:charsets.u
-- problem: column:charsets.w
-- problem: column:charsets.raw
-- problem: column:bare.dropped
-- problem: column:dates.zero
-- problem: column:dates.part
-- problem: column:odd.zero
-- problem: column:odd.marks
-- problem: column:odd.raw
-- problem: column:odd.engine_note
-- problem: index:odd.odd_note
-- problem: option:noted.secondary_engine_attribute
-- problem: primary:backwards
-- problem: column:counted.id
-- problem: check:twice.twice_chk_1
-- problem: option:legacy.pack_keys
create table odd (
    zero int comment '0',
    marks set('a', '😀'),
    raw varbinary(8) default x'00ff',
    engine_note int secondary_engine_attribute '{"a": 1}',
    key odd_note (zero) secondary_engine_attribute '{"a": 1}'
);
create table noted (id int) secondary_engine_attribute='{"a": 1}';
create table backwards (id int not null, primary key (id desc));
create table counted (id int auto_increment, other int, primary key (other, id), key (id));
create table twice (a int check (a > 0));
create table legacy (id int) engine=myisam pack_keys=1;
create table empty_lengths (v varchar(0), b binary(0), vb varbinary(0), ok char(0));
create table linked (id int) connection='mysql://elsewhere';
create table part (i int) engine=myisam;
create table merged (i int) engine=merge union=(part) insert_method=last;
create table extended (id int) autoextend_size=4M;
create table bytes (
    a varchar(20) default (concat(_latin1 x'e9', 'x')),
    b varchar(20) as (concat(_binary x'ff', 'x'))
);
create table charsets (
    g enum('a', '😀') character set gb18030,
    u enum('a', '?') character set utf16,
    w enum('a', '?') character set utf32,
    raw enum('a', 'b') character set binary
);
create table bare (kept int, dropped int, text_body text);
alter table bare alter dropped drop default;
set session sql_mode = '';
create table dates (zero date default '0000-00-00', part datetime default '2020-00-10 00:00:00');
set session sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE';
