-- Per-call display label for the agent role: the name the agent gives in the greeting wins over a wrong extension guess.
-- agent_label_source: 'extension' | 'spoken_known' | 'neutral'. Idempotent; only our own v_pbx_ci_transcripts table is touched.
ALTER TABLE v_pbx_ci_transcripts ADD COLUMN IF NOT EXISTS agent_label text;
ALTER TABLE v_pbx_ci_transcripts ADD COLUMN IF NOT EXISTS agent_label_source text;
ALTER TABLE v_pbx_ci_transcripts ADD COLUMN IF NOT EXISTS agent_spoken_name text;
