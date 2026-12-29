-- problem: column:odd.zero
-- problem: column:odd.marks
-- problem: column:odd.raw
-- problem: column:odd.engine_note
-- problem: index:odd.odd_note
-- problem: option:noted.engine_attribute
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
