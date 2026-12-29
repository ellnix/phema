-- Names that Laravel splits or reads as something else.
-- problem: column:named.a.b
-- problem: column:named.c,d
-- problem: table:dot.ted
-- problem: index:named.e.f
create table named (`a.b` int, `c,d` int, g int, key `e.f` (g));
create table `dot.ted` (id int);
