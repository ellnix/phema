create extension if not exists postgis;
create extension if not exists vector;

create table users (
    id bigserial primary key,
    email varchar(255) not null unique,
    name varchar(100) not null default 'O''Brien',
    active boolean not null default '1',
    role varchar(255) not null default 'member' check (role in ('admin', 'member')),
    uuid uuid,
    ip inet,
    mac macaddr,
    created_at timestamp(0),
    updated_at timestamp(0) with time zone default current_timestamp
);
comment on table users is 'People who can sign in';
comment on column users.email is 'it''s unique, C:\temp';

create table posts (
    id integer generated always as identity,
    user_id bigint not null,
    parent_id integer,
    title varchar(255) not null,
    body text,
    price numeric(8,2) not null default '0',
    views integer not null default 0,
    score real,
    ratio double precision,
    day date default '2024-01-01',
    at time(0),
    meta jsonb default '{"a": 1}',
    raw bytea,
    place geography(point, 4326),
    shape geometry(polygon),
    embedding vector(3) default '[1,2,3]',
    words tsvector generated always as (to_tsvector('english', title)) stored,
    constraint posts_pkey primary key (id),
    constraint posts_user_id_foreign foreign key (user_id) references users (id) on delete cascade on update restrict,
    constraint posts_parent_id_foreign foreign key (parent_id) references posts (id) on delete set null deferrable initially deferred
);
create index posts_title_day_index on posts (title, day);
create index posts_meta_index on posts using gin (meta);
create index posts_body_hash on posts using hash (body);
create index posts_place_index on posts using gist (place);
create index posts_shape_index on posts using gist (shape);
create index posts_words_index on posts using gin (words);
create index posts_embedding_index on posts using hnsw (embedding vector_cosine_ops);
create index posts_search_index on posts using gin ((to_tsvector('english', title) || to_tsvector('english', body)));
