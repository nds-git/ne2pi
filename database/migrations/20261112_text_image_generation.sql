BEGIN;
ALTER TABLE avatar_batches ALTER COLUMN polza_source_file_id DROP NOT NULL;
ALTER TABLE avatar_batches ADD COLUMN IF NOT EXISTS prompt TEXT NOT NULL DEFAULT '';
ALTER TABLE avatar_batches ADD COLUMN IF NOT EXISTS variant_count SMALLINT NOT NULL DEFAULT 3;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname='avatar_batches_variant_count_check') THEN ALTER TABLE avatar_batches ADD CONSTRAINT avatar_batches_variant_count_check CHECK (variant_count BETWEEN 2 AND 3); END IF; END $$;
COMMIT;
