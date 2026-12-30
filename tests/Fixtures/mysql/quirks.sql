-- Things a server reports oddly, or accepts and migrations never write.
create table `Défauts` (
    `é` int,
    `order` int,
    `key` varchar(10) default 'key',
    model varchar(100) default 'App\\Models\\User',
    quoted varchar(30) default '\'quoted\'',
    control varchar(20) default 'a\tb\r\n\0z\Z',
    emoji varchar(10) default '😀',
    letters varchar(20) default 'Ünï',
    drawn varchar(40) default (concat('😀é', '?\\')),
    computed varchar(40) as (concat(`é`, '😀ü')) stored,
    negated int default (-(1)),
    nothing int default (null),
    truth boolean default (true),
    choices enum('a\nb', 'é', 'c,d') default 'a\nb',
    padded int(5),
    wide bigint(3) unsigned,
    mixed text character set ascii,
    bytes varchar(10) character set binary,
    `tiny flag` tinyint(1) unsigned default 1,
    ratio decimal(5,0) unsigned,
    index `é index` (`é`, `order`)
) comment 'Ünï \\ ''quoted''';
create table hints (
    a int, b varchar(100) column_format fixed, c int storage disk,
    key hinted (a) using btree,
    key sized (b) key_block_size=8,
    key hashed (c) using hash,
    key commented (a, c) comment 'not kept'
);
create table spaced (
    id int, z_first point srid 4326, x int, a_second point srid 3857, plain point,
    last_one geometry srid 4326 not null
);
create table counted (id int auto_increment, name varchar(10), primary key (id)) auto_increment=100;
insert into counted (name) values ('a');
create table hidden_key (id int auto_increment invisible primary key, shown int, both_ int as (1) stored invisible);
create table documents (config json, amount varchar(20) as (config->>"$.money") virtual, flag int default (json_length(json_array(1, 2))));
create table marked (a varchar(9) not null default 'a?', b varchar(9) not null default '😀');
-- Storage, which is not preserved.
create table extended (id int) autoextend_size=4M;
-- A default beyond utf8mb3 is written as hexadecimal, in the column's own character set.
create table wide_marks (
    a varchar(9) character set utf32 default '😀',
    b varchar(9) character set utf16 default '😀',
    c varchar(9) character set utf16le default '😀',
    d varchar(9) character set gb18030 default '😀',
    e varchar(9) character set utf32 default _utf32 0x00010041,
    f varchar(9) character set utf16 default _utf16 0xD880DC80
);
-- Names that PHP would take for numbers.
create table `1` (`7` int, a int, unique key `5` (a), key `3` (`7`), constraint `9` foreign key (`7`) references `1` (a));
