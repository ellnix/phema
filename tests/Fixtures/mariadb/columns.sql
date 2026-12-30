create table types (
    id bigint unsigned auto_increment primary key,
    flag tinyint(1) not null default 42,
    yes boolean not null default true,
    no bool default false,
    tiny tinyint, small smallint unsigned, medium mediumint, plain int(5), big bigint unsigned,
    price decimal(12,6) unsigned default 1.5,
    ratio float unsigned, measure double,
    tiny_body tinytext, body text, medium_body mediumtext, long_body longtext, raw blob,
    fixed binary(16), packed varbinary(16),
    code char(26), uuid char(36), title varchar(17),
    day date, at time(3), seen datetime, made year,
    payload json,
    choice enum('a','b,b','quote''x') default 'quote''x',
    many set('a','bb','quote''x') default 'a,bb'
);
create table places (
    id int primary key,
    anywhere geometry, spot point ref_system_id=4326 not null, track linestring, area polygon,
    group_of geometrycollection, spots multipoint, tracks multilinestring, areas multipolygon,
    spatial key places_spot_custom (spot)
);
