-- pbx_call_intel grading / reports / sentiment. Idempotent. Only v_pbx_ci_* objects are created or altered.

CREATE TABLE IF NOT EXISTS v_pbx_ci_score_items (
  uuid uuid PRIMARY KEY, domain_uuid uuid NOT NULL, score_uuid uuid NOT NULL, call_uuid uuid NOT NULL,
  item_key text NOT NULL,
  answer numeric,                 -- raw answer: yes_no 0/1, scale_1_5 1..5
  points numeric,                 -- 0..100; NULL when not applicable
  weight numeric NOT NULL DEFAULT 1,
  applicable boolean NOT NULL DEFAULT true,
  evidence text, evidence_t numeric,   -- first evidence quote, and its start time in seconds (NULL if not located)
  insert_date timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX IF NOT EXISTS v_pbx_ci_score_items_uq ON v_pbx_ci_score_items (score_uuid, item_key);
CREATE INDEX IF NOT EXISTS v_pbx_ci_score_items_key_idx ON v_pbx_ci_score_items (item_key);
CREATE INDEX IF NOT EXISTS v_pbx_ci_score_items_call_idx ON v_pbx_ci_score_items (call_uuid);

ALTER TABLE v_pbx_ci_scores ADD COLUMN IF NOT EXISTS grade text;
ALTER TABLE v_pbx_ci_scores ADD COLUMN IF NOT EXISTS rubric_version text;
ALTER TABLE v_pbx_ci_scores ADD COLUMN IF NOT EXISTS agent_extension text;
ALTER TABLE v_pbx_ci_scores ADD COLUMN IF NOT EXISTS call_start timestamptz;
ALTER TABLE v_pbx_ci_scores ADD COLUMN IF NOT EXISTS reviewed_at timestamptz;
ALTER TABLE v_pbx_ci_scores ADD COLUMN IF NOT EXISTS reviewed_by text;
ALTER TABLE v_pbx_ci_scores ADD COLUMN IF NOT EXISTS sentiment_agent_avg numeric;
ALTER TABLE v_pbx_ci_scores ADD COLUMN IF NOT EXISTS sentiment_cust_avg numeric;
ALTER TABLE v_pbx_ci_scores ADD COLUMN IF NOT EXISTS sentiment_cust_delta numeric;
CREATE INDEX IF NOT EXISTS v_pbx_ci_scores_domain_start_idx ON v_pbx_ci_scores (domain_uuid, call_start);
CREATE INDEX IF NOT EXISTS v_pbx_ci_scores_agent_start_idx ON v_pbx_ci_scores (agent_extension, call_start);

ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS overlap_pct numeric;
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS agent_wpm numeric;
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS cust_wpm numeric;
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS longest_silence_s numeric;

CREATE TABLE IF NOT EXISTS v_pbx_ci_sentiment (
  uuid uuid PRIMARY KEY, domain_uuid uuid NOT NULL, call_uuid uuid NOT NULL,
  speaker text NOT NULL,                    -- 'a' agent | 'c' customer
  t_start numeric NOT NULL, t_end numeric NOT NULL,
  score numeric NOT NULL,                   -- -1..1
  label text NOT NULL,                      -- neg | neu | pos
  insert_date timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS v_pbx_ci_sentiment_call_idx ON v_pbx_ci_sentiment (call_uuid, speaker, t_start);
