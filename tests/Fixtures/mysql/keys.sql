create table signed_keys (id int auto_increment primary key);
create table unsigned_keys (id int unsigned auto_increment primary key);
create table composite (id bigint unsigned auto_increment, part int not null, primary key (id, part));
create table parents (id bigint unsigned primary key, part int not null, unique key parents_pair (id, part));
create table children (
    id int primary key,
    a bigint unsigned, b bigint unsigned, c bigint unsigned, d bigint unsigned, e int,
    constraint fk_none foreign key (a) references parents (id),
    constraint fk_restrict foreign key (b) references parents (id) on delete restrict on update restrict,
    constraint fk_cascade foreign key (c) references parents (id) on delete cascade on update cascade,
    constraint fk_pair foreign key (d, e) references parents (id, part) on delete set null on update set null
);
create table nodes (id int primary key, parent int, constraint nodes_parent foreign key (parent) references nodes (id));
