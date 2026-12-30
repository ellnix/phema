-- Expressions that a loaded database could not evaluate, or would write differently.
-- problem: column:t.salt
-- problem: column:t.question
-- problem: column:t.cast_through
-- problem: column:t.other_function
-- problem: column:t.own_function
-- problem: column:t.shout
-- problem: function:local
create extension pgcrypto;
create extension citext;
create schema other;
create function other.far() returns int language sql as 'select 1';
create function local() returns int language sql as 'select 1';
create table t (
    salt text default gen_salt('bf'),
    question boolean default ('{"a": 1}'::jsonb ? 'a'),
    cast_through text default ('X'::citext)::text,
    other_function int default other.far(),
    own_function int default local(),
    word varchar,
    shout text generated always as (upper(word) || '!') stored
);
