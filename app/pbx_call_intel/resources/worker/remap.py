"""Re-run only the speaker mapping on existing transcripts (no AI calls). Usage: remap.py"""
import sys, os, json
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from common import q, connect, channel_default
import dsp

def main():
    c = connect(); n = ch = 0; changed = []
    rows = q(c, "select t.uuid, t.call_uuid, t.words, t.segments, t.speaker_map, k.source_channels, s.agent_channel, "
                "(select data from v_pbx_ci_tone where call_uuid=k.uuid order by insert_date desc limit 1) tone "
                "from v_pbx_ci_transcripts t join v_pbx_ci_calls k on k.uuid=t.call_uuid "
                "join v_pbx_ci_settings s on s.domain_uuid=k.domain_uuid where coalesce(k.source_channels,1)>=2")
    for r in rows:
        energy = (r["tone"] or {}).get("energy")
        m, note = dsp.checked_speaker_map(r["segments"] or [], energy, channel_default(r["agent_channel"]), r["words"] or [])
        n += 1
        if m != (r["speaker_map"] or {}):
            ch += 1
            changed.append(str(r["call_uuid"]))
        q(c, "update v_pbx_ci_transcripts set speaker_map=%s, speaker_map_note=%s, update_date=now() where uuid=%s", (json.dumps(m), note, r["uuid"]))
    print("remapped", n, "changed", ch)
    print("changed_calls", ",".join(changed))

if __name__ == "__main__":
    main()
