-- pbx_call_intel post-call analytics data. Idempotent. Only v_pbx_ci_* objects are created or altered.

-- 1. AI insights, one row per call (same scoring call as the score)
CREATE TABLE IF NOT EXISTS v_pbx_ci_insights (
  uuid uuid PRIMARY KEY, domain_uuid uuid NOT NULL, call_uuid uuid NOT NULL,
  summary text, topic text,
  resolved text,                 -- yes | no | unclear | NULL (model gave a bad value)
  issues jsonb, action_items jsonb, outcomes jsonb,   -- [{"text":"..","quote":"verbatim","t":12.3|null}]
  flags jsonb, model text,
  insert_date timestamptz NOT NULL DEFAULT now(), update_date timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX IF NOT EXISTS v_pbx_ci_insights_call_uq ON v_pbx_ci_insights (call_uuid);
CREATE INDEX IF NOT EXISTS v_pbx_ci_insights_domain_idx ON v_pbx_ci_insights (domain_uuid, resolved);

-- 2. local DSP (from the stored per-channel energy)
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS loudness_db jsonb;   -- {"step":1,"agent":[dB per second],"customer":[..]}; NULL on mono
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS nontalk_s numeric;   -- both channels silent
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS nontalk_pct numeric;
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS interruptions_count integer;
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS interruptions_s numeric;
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS interruptions jsonb; -- [{"t":sec,"by":"agent|customer","s":overlap sec}]
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS talk_agent_s numeric;
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS talk_customer_s numeric;
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS talk_agent_pct numeric;
ALTER TABLE v_pbx_ci_tone ADD COLUMN IF NOT EXISTS talk_customer_pct numeric;

-- 3. sentiment per quarter of the call, -5..+5 (30 s windows from v_pbx_ci_sentiment, x5); NULL quarter = no window of that speaker
CREATE TABLE IF NOT EXISTS v_pbx_ci_sentiment_q (
  uuid uuid PRIMARY KEY, domain_uuid uuid NOT NULL, call_uuid uuid NOT NULL,
  agent_q1 numeric, agent_q2 numeric, agent_q3 numeric, agent_q4 numeric, agent_overall numeric,
  customer_q1 numeric, customer_q2 numeric, customer_q3 numeric, customer_q4 numeric, customer_overall numeric,
  trend text,                    -- customer Q4 - Q1: up (>= 0.4) | down (<= -0.4) | flat | NULL
  trend_delta numeric,
  insert_date timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX IF NOT EXISTS v_pbx_ci_sentiment_q_call_uq ON v_pbx_ci_sentiment_q (call_uuid);

-- 4. categories: rule table + matches per call
CREATE TABLE IF NOT EXISTS v_pbx_ci_categories (
  uuid uuid PRIMARY KEY, domain_uuid uuid NOT NULL,
  name text NOT NULL,
  match_type text NOT NULL DEFAULT 'keyword',    -- keyword (whole word, trailing * = prefix) | phrase (words in a row)
  terms text NOT NULL,                           -- comma separated
  enabled boolean NOT NULL DEFAULT true,
  alert boolean NOT NULL DEFAULT false,
  insert_date timestamptz NOT NULL DEFAULT now(), update_date timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX IF NOT EXISTS v_pbx_ci_categories_name_uq ON v_pbx_ci_categories (domain_uuid, name);

CREATE TABLE IF NOT EXISTS v_pbx_ci_call_categories (
  uuid uuid PRIMARY KEY, domain_uuid uuid NOT NULL, call_uuid uuid NOT NULL,
  category_uuid uuid, name text NOT NULL, alert boolean NOT NULL DEFAULT false,
  match_count integer NOT NULL DEFAULT 0,
  matches jsonb,                                 -- [{"t":sec,"term":"cancel","spk":"agent|customer|unknown"}] (first 50)
  insert_date timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS v_pbx_ci_call_categories_call_idx ON v_pbx_ci_call_categories (call_uuid);
CREATE INDEX IF NOT EXISTS v_pbx_ci_call_categories_name_idx ON v_pbx_ci_call_categories (domain_uuid, name);

-- seed examples for every domain that uses the app (only when that name does not exist yet)
INSERT INTO v_pbx_ci_categories (uuid, domain_uuid, name, match_type, terms, enabled, alert)
SELECT md5(random()::text || clock_timestamp()::text || s.domain_uuid::text || v.name)::uuid, s.domain_uuid, v.name, v.mt, v.terms, true, v.alert
FROM v_pbx_ci_settings s
CROSS JOIN (VALUES
  ('Cancellation', 'keyword', 'cancel, cancellation, cancelling, canceling', true),
  ('Billing',      'keyword', 'bill, billing, invoice, charge, charged', false),
  ('Escalation',   'keyword', 'manager, supervisor', true),
  ('Complaint',    'keyword', 'complaint, complain, unhappy, frustrated', true)
) AS v(name, mt, terms, alert)
WHERE NOT EXISTS (SELECT 1 FROM v_pbx_ci_categories c WHERE c.domain_uuid = s.domain_uuid AND c.name = v.name);
