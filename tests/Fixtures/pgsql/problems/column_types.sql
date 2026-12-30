-- problem: column:t.small_array
-- problem: column:t.long_array
-- problem: column:t.anything
-- problem: column:t.money
-- problem: column:t.bits
-- problem: column:t.net
-- problem: column:t.span
create table t (small_array int4[], long_array int8[], anything numeric, money money, bits bit(3), net cidr, span interval);
