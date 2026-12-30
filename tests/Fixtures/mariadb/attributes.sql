create table facts (
    config json,
    title varchar(100) collate utf8mb4_bin not null default 'plain',
    code varchar(20) character set ascii collate ascii_bin,
    money varchar(20) generated always as (json_value(config, '$.money')) virtual,
    shouted varchar(200) generated always as (concat(title, 'x\'é')) stored,
    quiet varchar(200) generated always as (concat(title, '?')) virtual invisible,
    hidden int invisible default 1,
    changed datetime invisible default current_timestamp on update current_timestamp
);
create table hidden_counter (id int auto_increment invisible primary key, name int);
create table latin (name varchar(20)) default charset=latin1 collate latin1_bin;
create table swedish (name varchar(20)) default charset=latin1;
create table old_engine (id int primary key, name varchar(20)) engine=myisam comment='kept';
