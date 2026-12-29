create table `Order Items` (
    `Id-1` int primary key,
    `Col A` varchar(100),
    body text,
    spot point not null,
    unique key `Unique Col` (`Col A`),
    key `multi-part` (`Col A`, `Id-1`) comment 'not kept',
    fulltext key body_text (body),
    spatial key spot_custom (spot)
);
create table cache (a int, b int, key hashed (a), key tree (b) using btree) engine=memory;
