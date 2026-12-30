-- problem: index:events.events_newest
-- problem: index:events.events_prefix
-- problem: index:events.events_lowered
-- problem: index:events.events_hidden
-- problem: index:events.events_parsed
create table events (
    id int not null primary key,
    created datetime,
    event_type varchar(100),
    body text,
    key events_newest (created desc, id desc),
    key events_prefix (event_type(16)),
    key events_lowered ((lower(event_type))),
    key events_hidden (created) invisible,
    fulltext key events_parsed (body) with parser ngram
);
