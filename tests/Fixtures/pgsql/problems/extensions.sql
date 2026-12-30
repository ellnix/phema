-- problem: column:t.word
-- problem: index:t.trigrams
create extension citext;
create extension pg_trgm;
create table t (word citext, name text);
create index trigrams on t using gin (name gin_trgm_ops);
