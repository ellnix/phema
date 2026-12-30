-- problem: index:events.events_prefix
-- problem: index:events.events_hidden
create table events (
    id int not null primary key,
    created datetime,
    event_type varchar(100),
    key events_prefix (event_type(16)),
    key events_hidden (created) ignored
);
