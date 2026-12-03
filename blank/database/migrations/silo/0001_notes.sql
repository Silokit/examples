-- The application's own data. Every table with business data has a silo_id and is protected by
-- Core's Silo isolation (forced row-level security); Core's migrator refuses to finish otherwise.
CREATE TABLE myapp_notes (
    silo_id    text        NOT NULL DEFAULT silokit_current_silo(),
    note_id    text        PRIMARY KEY CHECK (note_id ~ '^note_[0-9a-f]{24}$'),
    author     text        NOT NULL,
    body       text        NOT NULL CHECK (btrim(body) <> '' AND char_length(body) <= 2000),
    created_at timestamptz NOT NULL DEFAULT now()
);
SELECT silokit_protect_table('myapp_notes');
