-- Only the check that enum() writes becomes an enum.
-- problem: check:t.regex
-- problem: check:t.none_of
-- problem: check:t.either
-- problem: check:t.on_text
-- problem: check:t.short
-- problem: check:t.two_columns
-- problem: check:t.not_valid
-- problem: column:t.slashed
-- problem: exclusion:t.no_overlap
create table t (
    a varchar(255) constraint regex check (a ~ '^O\.[0-9]+$'),
    b varchar(255) constraint none_of check (b <> all (array['x', 'y'])),
    c varchar(255) constraint either check (c = 'x' or c = 'y'),
    d text constraint on_text check (d in ('x', 'y')),
    e varchar(20) constraint short check (e in ('x', 'y')),
    f int,
    g int,
    h varchar(255),
    slashed varchar(255) check (slashed in ('x\y')),
    constraint two_columns check (f < g),
    constraint no_overlap exclude using btree (f with =)
);
alter table t add constraint not_valid check (h in ('x')) not valid;
