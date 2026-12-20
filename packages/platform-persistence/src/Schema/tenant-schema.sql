WITH exceptions AS (
    SELECT * FROM jsonb_to_recordset(CAST(? AS jsonb)) AS e(schema text, "table" text, rule text)
),
tenants AS (
    SELECT c.oid, n.nspname, c.relname, format('%I.%I', n.nspname, c.relname) AS label,
           c.relrowsecurity, c.relforcerowsecurity, a.attnotnull, pg_get_expr(d.adbin, d.adrelid) AS tenant_default,
           coalesce(e.rule, 'standard') AS rule,
           CASE WHEN e.rule IN ('nullable-idempotency-key', 'nullable-tenant')
               THEN $expr$(NOT (tenant_id IS DISTINCT FROM (NULLIF(current_setting('app.tenant_id'::text, true), ''::text))::uuid))$expr$
               ELSE $expr$(tenant_id = (NULLIF(current_setting('app.tenant_id'::text, true), ''::text))::uuid)$expr$
           END AS predicate
    FROM pg_class c
    JOIN pg_namespace n ON n.oid = c.relnamespace
    JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'tenant_id' AND NOT a.attisdropped
    LEFT JOIN pg_attrdef d ON d.adrelid = c.oid AND d.adnum = a.attnum
    LEFT JOIN exceptions e ON e.schema = n.nspname AND e."table" = c.relname
    WHERE c.relkind IN ('r', 'p') AND n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
),
unique_keys AS (
    SELECT i.indrelid, idx.relname, i.indisprimary, i.indnullsnotdistinct, i.indpred IS NULL AS full_index,
           ARRAY(
               SELECT a.attname::text
               FROM unnest(i.indkey) WITH ORDINALITY AS k(num, pos)
               LEFT JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.num
               WHERE k.pos <= i.indnkeyatts
               ORDER BY k.pos
           ) AS cols
    FROM pg_index i
    JOIN pg_class idx ON idx.oid = i.indexrelid
    WHERE i.indisunique
),
keys AS (
    SELECT t.*, pk.cols AS pk,
           ARRAY(
               SELECT DISTINCT a.attname::text
               FROM pg_partition_tree(pg_partition_root(t.oid)) tree
               JOIN pg_partitioned_table pt ON pt.partrelid = tree.relid
               JOIN pg_attribute a ON a.attrelid = pt.partrelid AND a.attnum = ANY(pt.partattrs)
           ) AS partition_cols
    FROM tenants t
    LEFT JOIN unique_keys pk ON pk.indrelid = t.oid AND pk.indisprimary
),
foreign_keys AS (
    SELECT f.conname, f.conrelid, f.confmatchtype, src.label, src.rule AS source_rule, dst.label AS target, dst.rule, dst.pk,
           ARRAY(SELECT a.attname::text FROM unnest(f.conkey) WITH ORDINALITY k(num, pos)
                 JOIN pg_attribute a ON a.attrelid = f.conrelid AND a.attnum = k.num ORDER BY k.pos) AS local_cols,
           ARRAY(SELECT a.attname::text FROM unnest(f.confkey) WITH ORDINALITY k(num, pos)
                 JOIN pg_attribute a ON a.attrelid = f.confrelid AND a.attnum = k.num ORDER BY k.pos) AS target_cols
    FROM pg_constraint f
    JOIN tenants src ON src.oid = f.conrelid
    JOIN keys dst ON dst.oid = f.confrelid
    WHERE f.contype = 'f'
),
-- An optional reference has a tenant column of its own, which its CHECK ties to tenant_id while it is set.
reference_keys AS (
    SELECT k.*,
           k.rule <> 'tenant-root' AND k.local_cols[1] <> 'tenant_id' AS optional,
           CASE WHEN k.rule = 'tenant-root'
               THEN k.local_cols[1] = 'tenant_id' AND k.target_cols = ARRAY['tenant_id']
               ELSE k.target_cols[1:2] = ARRAY['tenant_id', 'id']
                    AND NOT (cardinality(k.target_cols) > 2 AND k.target_cols IS DISTINCT FROM k.pk)
                    AND (k.local_cols[1] = 'tenant_id' OR k.source_rule IN ('standard', 'tenant-root'))
           END AS mapped
    FROM foreign_keys k
),
violations AS (
    SELECT format('%I.%I: exception %s has no tenant table', e.schema, e."table", e.rule) AS message
    FROM exceptions e LEFT JOIN tenants t ON t.nspname = e.schema AND t.relname = e."table"
    WHERE t.oid IS NULL

    UNION ALL
    SELECT label || ': missing ENABLE ROW LEVEL SECURITY' FROM tenants WHERE NOT relrowsecurity
    UNION ALL
    SELECT label || ': missing FORCE ROW LEVEL SECURITY' FROM tenants WHERE NOT relforcerowsecurity
    UNION ALL
    SELECT label || ': missing FOR ALL policy with both USING and WITH CHECK ' || predicate
    FROM tenants t
    WHERE NOT EXISTS (
        SELECT FROM pg_policy p WHERE p.polrelid = t.oid AND p.polcmd = '*'
          AND pg_get_expr(p.polqual, p.polrelid) = t.predicate
          AND pg_get_expr(p.polwithcheck, p.polrelid) = t.predicate
    )

    UNION ALL
    SELECT label || ': expected PRIMARY KEY ' ||
           CASE WHEN rule = 'tenant-root' THEN '(tenant_id)' WHEN rule IN ('nullable-idempotency-key', 'nullable-tenant') THEN '(id)'
                     ELSE '(tenant_id, id) with any required partition columns' END
    FROM keys
    WHERE pk IS NULL OR CASE rule
        WHEN 'tenant-root' THEN pk <> ARRAY['tenant_id']
        WHEN 'nullable-idempotency-key' THEN pk <> ARRAY['id']
        WHEN 'nullable-tenant' THEN pk <> ARRAY['id']
        ELSE pk[1:2] <> ARRAY['tenant_id', 'id'] OR NOT pk[3:] <@ partition_cols
    END

    UNION ALL
    SELECT format('%s: UNIQUE index %I must start with tenant_id', t.label, u.relname)
    FROM tenants t JOIN unique_keys u ON u.indrelid = t.oid
    WHERE NOT u.indisprimary AND u.cols[1] IS DISTINCT FROM 'tenant_id'

    UNION ALL
    SELECT label || ': expected nullable tenant_id defaulting to app.tenant_id'
    FROM tenants WHERE rule = 'nullable-idempotency-key' AND (
        attnotnull OR tenant_default IS DISTINCT FROM $expr$(NULLIF(current_setting('app.tenant_id'::text, true), ''::text))::uuid$expr$
    )
    UNION ALL
    SELECT label || ': expected UNIQUE NULLS NOT DISTINCT (tenant_id, principal, idempotency_key)'
    FROM tenants t WHERE rule = 'nullable-idempotency-key' AND NOT EXISTS (
        SELECT FROM unique_keys u WHERE u.indrelid = t.oid AND u.indnullsnotdistinct AND u.full_index
          AND u.cols = ARRAY['tenant_id', 'principal', 'idempotency_key']
    )

    UNION ALL
    SELECT label || ': expected nullable tenant_id'
    FROM tenants WHERE rule = 'nullable-tenant' AND attnotnull
    UNION ALL
    SELECT format('%s: UNIQUE index %I must be NULLS NOT DISTINCT', t.label, u.relname)
    FROM tenants t JOIN unique_keys u ON u.indrelid = t.oid
    WHERE t.rule = 'nullable-tenant' AND NOT u.indisprimary AND NOT u.indnullsnotdistinct

    UNION ALL
    SELECT format('%s: FOREIGN KEY %I to %s must map %s', label, conname, target,
                  CASE WHEN rule = 'tenant-root' THEN 'tenant_id to tenant_id'
                       WHEN source_rule IN ('standard', 'tenant-root')
                           THEN '(tenant_id, <reference>, ...), or (<name>_tenant_id, <reference>, ...) when optional, to (tenant_id, id, ...)'
                       ELSE '(tenant_id, <reference>, ...) to (tenant_id, id, ...)' END)
    FROM reference_keys
    WHERE mapped IS NOT TRUE
    UNION ALL
    SELECT format('%s: FOREIGN KEY %I to %s over %I must be MATCH FULL', label, conname, target, local_cols[1])
    FROM reference_keys
    WHERE mapped AND optional AND confmatchtype <> 'f'
    UNION ALL
    SELECT format('%s: FOREIGN KEY %I to %s over %I needs CHECK (%I = tenant_id), enforced and valid', label, conname, target, local_cols[1], local_cols[1])
    FROM reference_keys r
    WHERE mapped AND optional AND NOT EXISTS (
        SELECT FROM pg_constraint c WHERE c.conrelid = r.conrelid AND c.contype = 'c' AND c.conenforced AND c.convalidated
          AND pg_get_expr(c.conbin, c.conrelid) = format('(%I = tenant_id)', r.local_cols[1])
    )

    -- A key to a partitioned table counts once, not again for the copy PostgreSQL keeps for each of its partitions.
    UNION ALL
    SELECT format('%s: FOREIGN KEY %I to %I.%I must be enforced and valid', src.label, f.conname, n.nspname, c.relname)
    FROM pg_constraint f
    JOIN tenants src ON src.oid = f.conrelid
    JOIN pg_class c ON c.oid = f.confrelid
    JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE f.contype = 'f' AND NOT (f.conenforced AND f.convalidated)
      AND NOT EXISTS (SELECT FROM pg_constraint p WHERE p.oid = f.conparentid AND p.conrelid = f.conrelid)
)
SELECT message FROM violations ORDER BY message
