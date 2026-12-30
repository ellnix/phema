-- A key into a partitioned table also leaves a copy per partition, which PostgreSQL 14 and 18
-- name differently, so the inspector's own test covers that.
-- problem: foreign:t.full_match
create table u (id int primary key);
create table t (u int constraint full_match references u match full);
