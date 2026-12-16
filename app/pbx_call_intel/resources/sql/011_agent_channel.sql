-- Per-call agent channel (stereo channel index 0/1 that carries the agent) and how it was decided
-- ('llm' | 'heuristic' | 'settings' | 'manual'). Idempotent; only our own v_pbx_ci_transcripts table is touched.
ALTER TABLE v_pbx_ci_transcripts ADD COLUMN IF NOT EXISTS agent_channel integer;
ALTER TABLE v_pbx_ci_transcripts ADD COLUMN IF NOT EXISTS agent_channel_source text;
