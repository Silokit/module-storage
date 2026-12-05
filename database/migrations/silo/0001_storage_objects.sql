-- Object storage (D44; contracts storage/object, lifecycle storage-object, rules storage.*). Metadata
-- only: content lives in the object's store at silos/<silo_id>/<object_id> (rule storage.path).
--   * a key is unique among the Silo's stored objects (storage.key; a replaced object is deleting
--     while its successor holds the key);
--   * the store, size, hash, key and owner are fixed once stored;
--   * status moves only stored -> deleting -> deleted, and only while retain_until has passed;
--   * retain_until only moves later (storage.retention).
-- Migrations only add.

CREATE TABLE storage_objects (
    silo_id           text        NOT NULL DEFAULT silokit_current_silo(),
    object_id         text        PRIMARY KEY CHECK (object_id ~ '^obj_[0-9A-HJKMNP-TV-Z]{26}$'),
    key               text        NOT NULL CHECK (key ~ '^[a-z0-9_-]+(/[a-z0-9_-]+)*\.[a-z0-9]{2,5}$' AND length(key) <= 255),
    content_type      text        NOT NULL CHECK (content_type ~ '^[a-z]+/[a-z0-9.+-]+$' AND length(content_type) <= 127),
    size_bytes        bigint      NOT NULL CHECK (size_bytes >= 0),
    sha256            text        NOT NULL CHECK (sha256 ~ '^sha256:[0-9a-f]{64}$'),
    store_id          text        NOT NULL CHECK (store_id ~ '^[a-z][a-z0-9_-]{1,63}$'),
    owner_persona_id  text        NULL CHECK (owner_persona_id ~ '^psn_[0-9A-HJKMNP-TV-Z]{26}$'),
    subject_ref_type  text        NULL CHECK (subject_ref_type ~ '^[a-z][a-z0-9_]{1,63}$'),
    subject_ref_id    text        NULL CHECK (char_length(subject_ref_id) BETWEEN 1 AND 200),
    retain_until      timestamptz NULL,
    status            text        NOT NULL DEFAULT 'stored' CHECK (status IN ('stored', 'deleting', 'deleted')),
    deletion_reason   text        NULL CHECK (deletion_reason IN ('deleted', 'replaced', 'person_erasure', 'silo_erasure')),
    created_at        timestamptz NOT NULL DEFAULT now(),
    deleted_at        timestamptz NULL,
    UNIQUE (silo_id, object_id),
    CHECK ((subject_ref_type IS NULL) = (subject_ref_id IS NULL)),
    CHECK ((status = 'deleted') = (deleted_at IS NOT NULL)),
    CHECK ((status = 'stored') = (deletion_reason IS NULL))
);
CREATE UNIQUE INDEX storage_objects_one_stored_key ON storage_objects (silo_id, key) WHERE status = 'stored';
CREATE INDEX storage_objects_deleting ON storage_objects (silo_id, created_at) WHERE status = 'deleting';
CREATE INDEX storage_objects_owner ON storage_objects (silo_id, owner_persona_id) WHERE owner_persona_id IS NOT NULL;
SELECT silokit_protect_table('storage_objects');

CREATE FUNCTION storage_objects_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF (NEW.silo_id, NEW.object_id, NEW.key, NEW.content_type, NEW.size_bytes, NEW.sha256, NEW.store_id, NEW.owner_persona_id,
        NEW.subject_ref_type, NEW.subject_ref_id, NEW.created_at)
       IS DISTINCT FROM (OLD.silo_id, OLD.object_id, OLD.key, OLD.content_type, OLD.size_bytes, OLD.sha256, OLD.store_id, OLD.owner_persona_id,
        OLD.subject_ref_type, OLD.subject_ref_id, OLD.created_at) THEN
        RAISE EXCEPTION 'a stored object keeps its content and identity' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
        (OLD.status = 'stored' AND NEW.status = 'deleting' AND (OLD.retain_until IS NULL OR OLD.retain_until <= now()))
        OR (OLD.status = 'deleting' AND NEW.status = 'deleted')) THEN
        RAISE EXCEPTION 'storage object % cannot move from % to %', OLD.object_id, OLD.status, NEW.status USING ERRCODE = 'check_violation';
    END IF;
    IF OLD.status = 'stored' AND NEW.retain_until IS DISTINCT FROM OLD.retain_until
       AND (NEW.retain_until IS NULL OR (OLD.retain_until IS NOT NULL AND NEW.retain_until < OLD.retain_until)) THEN
        RAISE EXCEPTION 'retention is only extended' USING ERRCODE = 'check_violation';
    END IF;
    IF OLD.status <> 'stored' AND NEW.retain_until IS DISTINCT FROM OLD.retain_until THEN
        RAISE EXCEPTION 'a deleted object keeps its retention' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER storage_objects_guard BEFORE UPDATE ON storage_objects
    FOR EACH ROW EXECUTE FUNCTION storage_objects_guard();

-- A Silo's current store and size limit (rule storage.store; D44 S3). No row: the installation's
-- defaults. Changes are audited by the module.
CREATE TABLE storage_silo_settings (
    silo_id          text        PRIMARY KEY DEFAULT silokit_current_silo(),
    current_store_id text        NULL CHECK (current_store_id ~ '^[a-z][a-z0-9_-]{1,63}$'),
    size_limit_bytes bigint      NULL CHECK (size_limit_bytes BETWEEN 1 AND 1073741824),
    updated_at       timestamptz NOT NULL DEFAULT now()
);
SELECT silokit_protect_table('storage_silo_settings');

-- Idempotent storage mutations: one result per principal, operation and key; the same key with a
-- different request is a conflict.
CREATE TABLE storage_requests (
    silo_id      text        NOT NULL DEFAULT silokit_current_silo(),
    principal_id text        NOT NULL,
    operation    text        NOT NULL CHECK (operation IN ('storeObject', 'deleteStorageObject', 'extendStorageRetention', 'setCurrentStore')),
    key_hash     text        NOT NULL CHECK (key_hash ~ '^sha256:[0-9a-f]{64}$'),
    request_hash text        NOT NULL CHECK (request_hash ~ '^sha256:[0-9a-f]{64}$'),
    result       jsonb       NOT NULL,
    created_at   timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (silo_id, principal_id, operation, key_hash)
);
SELECT silokit_protect_table('storage_requests');
