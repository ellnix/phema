-- problem: column:odd.zero
-- problem: column:odd.marks
-- problem: column:odd.drawn
-- problem: column:odd.computed
-- problem: column:counted.id
-- problem: check:twice.a
-- problem: check:twice.ten
-- problem: check:booked.during
-- problem: option:legacy.pack_keys
-- problem: option:legacy.transactional
create table odd (zero int comment '0', marks set('a', '😀'), drawn varchar(20) default (concat('😀', 'x')), computed varchar(20) as (concat('😀', 'y')));
create table counted (id int auto_increment, other int, primary key (other, id), key (id));
create table twice (a int check (a > 0), constraint ten check (a < 10));
create table booked (room int, s date, e date, period for during (s, e), unique (room, during without overlaps));
create table legacy (id int) engine=aria pack_keys=1 transactional=0;
