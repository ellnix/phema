-- problem: view:report
-- problem: function:answer
-- problem: procedure:work
-- problem: trigger:ordinary.audit
-- problem: event:nightly
-- problem: sequence:counter
create table ordinary (id int primary key);
create view report as select id from ordinary;
create function answer() returns int deterministic return 1;
create procedure work() select 1;
create trigger audit before insert on ordinary for each row set @x = 1;
create event nightly on schedule every 1 day do select 1;
create sequence counter;
