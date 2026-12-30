-- problem: view:v
-- problem: view:mv
-- problem: function:f
-- problem: function:f#2
-- problem: function:total
-- problem: procedure:p
-- problem: sequence:alone
-- problem: type:mood
-- problem: type:word64
-- problem: type:pair
-- problem: type:span
-- problem: collation:plain
-- problem: operator:===
-- problem: tsconfig:words
create view v as select 1 as a;
create materialized view mv as select 1 as a;
create function f(a int) returns int language sql as $body$ select 1 $body$;
create function f(a text) returns int language sql as $body$ select 1 $body$;
create procedure p() language sql as $$ select 1 $$;
create aggregate total (int) (sfunc = int4pl, stype = int);
create sequence alone;
create type mood as enum ('sad', 'happy');
create domain word64 as varchar(64);
create type pair as (a int, b int);
create type span as range (subtype = int);
create collation plain (locale = 'C');
create operator === (leftarg = int, rightarg = int, function = int4eq);
create text search configuration words (copy = english);
