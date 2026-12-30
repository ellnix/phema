-- Names that Laravel splits or reads as something else.
-- problem: column:named.a.b
-- problem: index:zero.0
-- problem: foreign:zero.0
-- problem: column:named.c,d
-- problem: table:dot.ted
-- problem: index:named.e.f
create table named (`a.b` int, `c,d` int, g int, key `e.f` (g));
create table `dot.ted` (id int);
create table zero (id int primary key, up int, key `0` (up), key other (up), constraint `0` foreign key (up) references zero (id));
