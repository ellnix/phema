-- problem: partition:events
-- problem: partition:events_early
-- problem: option:child.inherits
-- problem: option:fleeting.persistence
-- problem: option:filled.storage
-- problem: option:secured.row_level_security
-- problem: policy:secured.everyone
-- problem: trigger:secured.audit
-- problem: function:noop
-- problem: rule:secured.nothing
-- problem: statistics:filled.together
-- problem: publication:filled.published
-- problem: table:remote
create table events (at int) partition by range (at);
create table events_early partition of events for values from (0) to (10);
create table parent (id int);
create table child () inherits (parent);
create unlogged table fleeting (a int);
create table filled (a int, b int) with (fillfactor = 50);
create table secured (a int);
alter table secured enable row level security;
create policy everyone on secured using (true);
create function noop() returns trigger language plpgsql as $$ begin return new; end $$;
create trigger audit before insert on secured for each row execute function noop();
create rule nothing as on delete to secured do instead nothing;
create statistics together on a, b from filled;
create publication published for table filled;
create foreign data wrapper nowhere;
create server far foreign data wrapper nowhere;
create foreign table remote (a int) server far;
