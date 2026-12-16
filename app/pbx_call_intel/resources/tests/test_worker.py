import json, os, sys, unittest
sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "worker"))
import common, dsp, transcribe, score
from providers import openrouter

S = {"transcribe_model_primary": "nvidia/nemotron-3.5-transcribe", "transcribe_model_secondary": "deepgram/nova-3", "agent_channel": 0}


def resp(spk=True):
    sg = [{"start": 0, "end": 2, "text": "hello there", **({"speaker": "A"} if spk else {})},
          {"start": 2, "end": 4, "text": "hi how are you", **({"speaker": "B"} if spk else {})}]
    wd = [{"word": "hello", "start": 0, "end": 1}, {"word": "there", "start": 1, "end": 2},
          {"word": "hi", "start": 2, "end": 2.5}, {"word": "how", "start": 2.5, "end": 3}, {"word": "are", "start": 3, "end": 3.5}, {"word": "you", "start": 3.5, "end": 4}]
    return {"segments": sg, "words": wd, "text": "hello there hi how are you", "language": "en"}


class T(unittest.TestCase):
    def test_primary_ok(self):
        calls = []
        n, m, r = transcribe.transcribe_audio("k", "f", 100, S, lambda k, p, mo: calls.append(mo) or resp())
        self.assertEqual((m, r, calls), (S["transcribe_model_primary"], None, [S["transcribe_model_primary"]]))
        self.assertEqual([w["spk"] for w in n["words"]], [0, 0, 1, 1, 1, 1])

    def test_fallback_long(self):
        calls = []
        n, m, r = transcribe.transcribe_audio("k", "f", 3601, S, lambda k, p, mo: calls.append(mo) or resp())
        self.assertEqual((m, r, calls), ("deepgram/nova-3", "duration>3600", ["deepgram/nova-3"]))

    def test_fallback_no_speakers(self):
        def fn(k, p, mo): return resp(spk=(mo == "deepgram/nova-3"))
        n, m, r = transcribe.transcribe_audio("k", "f", 100, S, fn)
        self.assertEqual((m, r), ("deepgram/nova-3", "no_speaker_segments"))

    def test_fallback_error_after_one_retry(self):
        calls = []
        def fn(k, p, mo):
            calls.append(mo)
            if mo == S["transcribe_model_primary"]: raise RuntimeError("boom")
            return resp()
        n, m, r = transcribe.transcribe_audio("k", "f", 100, S, fn)
        self.assertEqual(calls.count(S["transcribe_model_primary"]), 2)   # one retry
        self.assertEqual((m, r), ("deepgram/nova-3", "error:RuntimeError"))

    def test_speaker_map(self):
        en = {"step": 0.1, "ch": [[-20] * 20 + [-80] * 20, [-80] * 20 + [-20] * 20]}
        segs = [{"s": 0, "e": 2, "spk": 0}, {"s": 2, "e": 4, "spk": 1}]
        self.assertEqual(dsp.speaker_map(segs, en, 0), {"0": "agent", "1": "customer"})
        self.assertEqual(dsp.speaker_map(segs, en, 1), {"0": "customer", "1": "agent"})
        self.assertEqual(dsp.speaker_map(segs, {"step": 0.1, "ch": [[-20] * 40]}, 0), {})   # mono -> unknown

    def test_request_shape(self):
        seen = {}
        class R:
            def raise_for_status(self): pass
            def json(self): return {}
        class Sess:
            def post(self, url, **kw): seen.update(url=url, **kw); return R()
        open("/tmp/_pci_t.mp3", "wb").write(b"x")
        openrouter.transcribe("SECRET", "/tmp/_pci_t.mp3", "m", session=Sess())
        self.assertEqual(seen["url"], "https://openrouter.ai/api/v1/audio/transcriptions")
        d = dict((k, v) for k, v in seen["data"] if k != "timestamp_granularities[]")
        self.assertEqual(json.loads(d["provider"]), {"data_collection": "deny"})
        self.assertEqual([v for k, v in seen["data"] if k == "timestamp_granularities[]"], ["segment", "word"])
        self.assertEqual((d["diarize"], d["response_format"], d["language"]), ("true", "verbose_json", "en"))
        self.assertNotIn("SECRET", json.dumps(seen["data"]))

    QN = {"questions": [{"id": "a", "text": "x", "type": "yes_no", "weight": 1}, {"id": "b", "text": "y", "type": "scale_1_5", "weight": 3}]}
    TR = {"words": [{"w": "hello", "s": 0, "e": 1, "spk": 0}], "speaker_map": {}, "text": "Hello there, how can I help you today?"}

    def _chat(self, content):
        return lambda k, body: {"choices": [{"message": {"content": json.dumps(content) if not isinstance(content, str) else content}}], "usage": {"prompt_tokens": 5, "completion_tokens": 3}}

    def test_score_grounded_and_flags(self):
        good = {"summary": "s", "topic": "t", "resolved": "no", "issues": [], "action_items": [], "outcomes": [], "answers": [
            {"id": "a", "applicable": True, "answer": 1, "evidence": ["Hello there, how can I help"], "reason": "r"},
            {"id": "b", "applicable": True, "answer": 5, "evidence": ["I will fix everything immediately"], "reason": "r"}]}
        res, flags, total, _ = score.score_call({}, self.TR, self.QN, "m", "k", self._chat(good))
        self.assertEqual(total, 100.0)
        self.assertEqual([f["type"] for f in flags], ["ungrounded_quote"])   # invented quote flagged, call kept

    def test_score_invalid_json_kept_as_flag(self):
        res, flags, total, _ = score.score_call({}, self.TR, self.QN, "m", "k", self._chat("not json"))
        self.assertIsNone(res); self.assertEqual(len(flags), 2)
        bad = {"summary": "s", "answers": [{"id": "a"}]}                       # schema violation
        res, flags, total, _ = score.score_call({}, self.TR, self.QN, "m", "k", self._chat(bad))
        self.assertIsNone(res)

    # ---- grading / sentiment ----
    STEREO_TR = {"words": [{"w": "hello", "s": 0.0, "e": 0.5, "spk": 0}, {"w": "hi", "s": 31.0, "e": 31.5, "spk": 1}],
                 "speaker_map": {}, "text": "hello hi"}
    ENERGY = {"step": 0.1, "ch": [[-20] * 10 + [-90] * 400, [-90] * 310 + [-20] * 10 + [-90] * 90]}
    INS = {"topic": "billing", "resolved": "yes", "issues": [{"text": "wrong charge", "quote": "hello"}],
           "action_items": [], "outcomes": [{"text": "greeted", "quote": "hi"}]}
    GOOD = {**INS, "summary": "s", "answers": [{"id": "a", "applicable": True, "answer": 1, "evidence": ["hello"], "reason": "r"},
                                       {"id": "b", "applicable": True, "answer": 5, "evidence": [], "reason": "r"}]}

    def test_grade_points_recompute(self):
        import grading
        self.assertEqual([grading.grade_for(x) for x in (100, 90, 89.9, 80, 79.94, 70, 60, 59.9, 0)], ["A", "A", "B", "B", "C", "C", "D", "F", "F"])
        self.assertEqual((grading.item_points(1, "yes_no"), grading.item_points(0, "yes_no"), grading.item_points(3, "scale_1_5")), (100.0, 0.0, 50.0))
        items = grading.build_items(self.GOOD, self.QN, self.STEREO_TR["words"])
        self.assertEqual(grading.recompute(items), score.total_score(self.GOOD, self.QN))
        na = {"summary": "s", "answers": [dict(self.GOOD["answers"][0], applicable=False), self.GOOD["answers"][1]]}
        self.assertEqual(grading.recompute(grading.build_items(na, self.QN, [])), score.total_score(na, self.QN))   # N/A drops out

    def test_duplicate_answer_ids_total_matches_items(self):
        import grading
        dup = dict(self.GOOD, answers=self.GOOD["answers"] + [{"id": "b", "applicable": True, "answer": 1, "evidence": [], "reason": "dup"},
                                                              {"id": "a", "applicable": True, "answer": 0, "evidence": [], "reason": "dup"}])
        res, flags, total, _ = score.score_call({}, self.TR, self.QN, "m", "k", self._chat(dup))
        self.assertEqual([a["id"] for a in res["answers"]], ["a", "b"])
        self.assertEqual(total, grading.recompute(grading.build_items(res, self.QN, self.TR["words"])))
        self.assertEqual(total, 100.0)
        self.assertIn("duplicate_answers", [f["type"] for f in flags])

    def test_sentiment_stored_and_bad_array_keeps_score(self):
        ok = dict(self.GOOD, agent_channel=0, sentiment=[{"t": 0, "spk": "a", "s": 0.4, "l": "pos"}, {"t": 30, "spk": "c", "s": -0.5, "l": "neg"}])
        res, flags, total, _ = score.score_call({"duration_s": 60}, self.STEREO_TR, self.QN, "m", "k", self._chat(ok), self.ENERGY, 0)
        self.assertEqual(total, 100.0); self.assertEqual(len(res["sentiment"]), 2); self.assertEqual(flags, [])
        for bad in ("nope", [{"t": 0, "spk": "x", "s": 0, "l": "neu"}], [{"t": 0, "spk": "a", "s": 7, "l": "pos"}], [{"t": 0}]):
            res, flags, total, _ = score.score_call({"duration_s": 60}, self.STEREO_TR, self.QN, "m", "k", self._chat(dict(self.GOOD, sentiment=bad)), self.ENERGY, 0)
            self.assertEqual(total, 100.0); self.assertEqual(res["sentiment"], [])
            self.assertIn("invalid_sentiment", [f["type"] for f in flags])
        res, flags, total, _ = score.score_call({"duration_s": 60}, self.STEREO_TR, self.QN, "m", "k", self._chat(self.GOOD), self.ENERGY, 0)
        self.assertEqual(total, 100.0); self.assertIn("missing_sentiment", [f["type"] for f in flags])

    def test_prompt_markers_and_mono_has_no_sentiment(self):
        import toneextras
        roles = toneextras.word_roles(self.STEREO_TR["words"], {}, self.ENERGY, 0)
        self.assertEqual(roles, ["agent", "customer"])
        t = score.transcript_text(self.STEREO_TR["words"], {}, roles, markers=True)
        self.assertIn("[t=0]", t); self.assertIn("[t=30]", t); self.assertIn("[Customer]", t)
        self.assertNotIn("sentiment", score.build_body("m", self.QN, "x", sentiment=False)["messages"][0]["content"])
        self.assertEqual(score.transcript_text(self.TR["words"], {}), "[Speaker 1] hello")   # unchanged without roles

    def test_tone_extras(self):
        import toneextras
        ov, ls = toneextras.overlap_and_silence({"step": 0.1, "ch": [[-20] * 20 + [-90] * 10, [-90] * 10 + [-20] * 10 + [-90] * 10]})
        self.assertEqual((ov, ls), (50.0, 1.0))   # 10 of 20 active frames overlap; 1.0 s of silence at the end
        words = [{"w": "w", "s": i * 0.5, "e": i * 0.5 + 0.4, "spk": 0} for i in range(40)]     # 40 words in ~20 s
        self.assertAlmostEqual(toneextras.wpm_by_role(words, ["agent"] * 40)["agent"], 40 / (19.9 / 60), delta=1)
        self.assertEqual(toneextras.wpm_by_role(words, [None] * 40), {"agent": None, "customer": None})

    def test_insights_validated_per_field_score_kept(self):
        self.assertEqual(score.canonical_topic("  auction  ", ["Auction", "Archiving"]), "Auction")
        self.assertEqual(score.canonical_topic("Auction bid display issue", ["Auction"]), "Auction")
        self.assertEqual(score.canonical_topic("Call transfer failure"), "Call transfer")
        rule = score.topic_rule(["Auction", "Archiving"])
        self.assertIn("Existing topics: Auction; Archiving", rule)
        self.assertIn("ONE or TWO words", rule)
        self.assertIn("Existing topics: Auction; Archiving", score.build_body("m", self.QN, "x", topics=["Auction", "Archiving"])["messages"][0]["content"])
        run = lambda r: score.score_call({"duration_s": 60}, self.STEREO_TR, self.QN, "m", "k", self._chat(r), self.ENERGY, 0)
        res, flags, total, _ = run(dict(self.GOOD, sentiment=[]))
        ins = res["insights"]
        self.assertEqual((ins["topic"], ins["resolved"], total), ("billing", "yes", 100.0))
        self.assertEqual(ins["issues"], [{"text": "wrong charge", "quote": "hello", "t": 0.0}])
        self.assertEqual(ins["outcomes"][0]["t"], 31.0)                       # located in the word list, not by the model
        bad = dict(self.GOOD, sentiment=[], resolved="maybe", topic=5, issues="x",
                   action_items=[{"text": "ok", "quote": "never said this"}, {"nope": 1}], outcomes=None)
        res, flags, total, _ = run(bad)
        ins = res["insights"]
        self.assertEqual(total, 100.0)                                         # a bad new field never drops the score
        self.assertEqual((ins["topic"], ins["resolved"], ins["issues"], ins["outcomes"]), (None, None, [], []))
        self.assertEqual(ins["action_items"], [{"text": "ok", "quote": "never said this", "t": None}])
        self.assertEqual(sorted({f["field"] for f in flags if f["type"] == "invalid_insight"}), ["action_items", "issues", "outcomes", "resolved", "topic"])
        self.assertIn("ungrounded_quote", [f["type"] for f in flags])
        res, flags, total, _ = run({"summary": "s", "answers": self.GOOD["answers"]})     # insights missing altogether
        self.assertEqual(total, 100.0); self.assertEqual(res["insights"]["summary"], "s")

    def test_schema_sent_to_model_is_strict_complete(self):
        for sent in (True, False):
            sch = score.build_body("m", self.QN, "x", sentiment=sent)["response_format"]["json_schema"]["schema"]
            self.assertEqual(sorted(sch["required"]), sorted(sch["properties"]))
            for k in ("topic", "resolved", "issues", "action_items", "outcomes", "summary"):
                self.assertIn(k, sch["properties"])

    def test_dsp_activity(self):
        # 1 s per 10 frames. agent talks 0-4 s, customer starts at 3 s (overlap 1.0 s) and talks to 6 s, then 2 s of silence
        a = [-20] * 40 + [-90] * 40
        c = [-90] * 30 + [-20] * 30 + [-90] * 20
        en = {"step": 0.1, "ch": [a, c]}
        r = dsp.call_activity(en, 0)
        self.assertEqual((r["nontalk_s"], r["nontalk_pct"]), (2.0, 25.0))
        self.assertEqual((r["talk_agent_s"], r["talk_customer_s"], r["talk_agent_pct"]), (4.0, 3.0, 57.1))
        self.assertEqual((r["interruptions_count"], r["interruptions_s"]), (1, 1.0))
        self.assertEqual(r["interruptions"], [{"t": 3.0, "by": "customer", "s": 1.0}])
        r1 = dsp.call_activity(en, 1)                                           # roles swap with the agent channel
        self.assertEqual(r1["interruptions"][0]["by"], "agent"); self.assertEqual(r1["talk_agent_s"], 3.0)
        short = dsp.call_activity({"step": 0.1, "ch": [[-20] * 40 + [-90] * 20, [-90] * 30 + [-20] * 5 + [-90] * 25]}, 0)
        self.assertEqual(short["interruptions_count"], 0)                       # 0.5 s overlap is not more than 0.5 s
        mono = dsp.call_activity({"step": 0.1, "ch": [a]}, 0)
        self.assertEqual((mono["nontalk_s"], mono["interruptions_count"], mono["talk_agent_s"]), (4.0, None, None))
        self.assertIsNone(dsp.loudness_per_second({"step": 0.1, "ch": [a]}, 0))
        ld = dsp.loudness_per_second(en, 0)
        self.assertEqual((len(ld["agent"]), ld["agent"][:5], ld["customer"][2:4]), (8, [-20, -20, -20, -20, -90], [-90, -20]))

    def test_sentiment_quarters_and_trend(self):
        import analytics
        w = lambda t, spk, s: {"t": t, "t_end": t + 30, "spk": spk, "s": s}
        e = [w(0, "a", 0.2), w(30, "a", 0.4), w(60, "a", 0.0), w(90, "a", 0.2), w(0, "c", -0.6), w(30, "c", -0.2), w(60, "c", 0.2), w(90, "c", 0.4)]
        r = analytics.sentiment_quarters(e, 120)
        self.assertEqual(r["customer"]["q"], [-3.0, -1.0, 1.0, 2.0]); self.assertEqual(r["customer"]["overall"], -0.25)
        self.assertEqual((r["trend"], r["trend_delta"]), ("up", 5.0)); self.assertEqual(r["agent"]["overall"], 1.0)
        flat = [w(0, "c", 0.04), w(90, "c", 0.1)]
        self.assertEqual(analytics.sentiment_quarters(flat, 120)["trend"], "flat")          # delta 0.3
        self.assertEqual(analytics.sentiment_quarters([w(0, "c", 0.1), w(90, "c", -0.1)], 120)["trend"], "down")  # delta -1.0
        edge = analytics.sentiment_quarters([w(0, "c", 0.0), w(90, "c", 0.08)], 120)         # delta exactly 0.4 -> up
        self.assertEqual((edge["trend_delta"], edge["trend"]), (0.4, "up"))
        self.assertIsNone(analytics.sentiment_quarters([w(0, "a", 0.5)], 120)["trend"])      # no customer
        self.assertIsNone(analytics.sentiment_quarters([], 120))

    def test_categories(self):
        import analytics
        words = [{"w": x, "s": i, "e": i + 0.5, "spk": 0} for i, x in enumerate(
            "I want to cancel my account, I am very Frustrated! Can I speak to a manager? cancellation fee, too much".split())]
        roles = ["customer"] * len(words); roles[0] = "agent"
        cats = [{"name": "Cancellation", "match_type": "keyword", "terms": "cancel, cancellation", "alert": True, "uuid": "1"},
                {"name": "Escalation", "match_type": "phrase", "terms": "speak to a manager", "alert": False, "uuid": "2"},
                {"name": "Prefix", "match_type": "keyword", "terms": "cancel*", "alert": False, "uuid": "3"},
                {"name": "None", "match_type": "keyword", "terms": "invoice", "alert": False, "uuid": "4"}]
        found = {c["name"]: m for c, m in analytics.categorise(cats, words, roles)}
        self.assertEqual([(m["t"], m["term"], m["spk"]) for m in found["Cancellation"]], [(3.0, "cancel", "customer"), (16.0, "cancellation", "customer")])
        self.assertEqual([m["t"] for m in found["Escalation"]], [12.0]); self.assertEqual(len(found["Prefix"]), 2)
        self.assertNotIn("None", found)
        roles[3] = "ivr"                                                                       # IVR words never match
        self.assertEqual(len({c["name"]: m for c, m in analytics.categorise(cats, words, roles)}["Cancellation"]), 1)

    GREET = ("Thank you for calling Acme. For sales, press one. For... Your call is being transferred. [on-hold music] Insurance office. "
             "Hi is Holly there. Yes speaking.").split()

    def _greet_words(self):
        ts = [0, .2, .4, .6, 1, 1.2, 1.4, 1.6, 1.8, 4.5, 4.7, 4.9, 5.1, 5.3, 8, 8.2]     # "For..." then a 3 s gap
        txt = ["Thank", "you", "for", "calling", "Acme.", "For", "sales,", "press", "one.", "Your", "call", "is", "being", "transferred.", "[on-hold music]", "Insurance"]
        return [{"w": w, "s": t, "e": t + .2, "spk": (1 if w == "[on-hold music]" else 2 if w == "Insurance" else 0)} for w, t in zip(txt, ts)] + \
               [{"w": "office.", "s": 8.5, "e": 8.7, "spk": 2}, {"w": "Hi", "s": 9.5, "e": 9.6, "spk": 0}]

    def test_mark_ivr_never_all_ivr_without_agent(self):
        words = [{"w": "thank you for calling", "s": 0, "e": 3, "spk": 0}, {"w": "press one", "s": 3, "e": 5, "spk": 1}]
        self.assertEqual(dsp.mark_ivr({"0": "customer", "1": "customer"}, words), {"0": "customer", "1": "customer"})
        self.assertEqual(dsp.mark_ivr({}, words), {})

    def test_mark_ivr_needs_agent_and_prompt_text(self):
        words = [{"w": "welcome to acme press one", "s": 0, "e": 3, "spk": 0}, {"w": "hello how can i help", "s": 3, "e": 4, "spk": 1},
                 {"w": "hi i need help", "s": 4, "e": 6, "spk": 2}, {"w": "sure", "s": 6, "e": 7, "spk": 1}]
        m = dsp.mark_ivr({"0": "customer", "1": "agent", "2": "customer"}, words)
        self.assertEqual(m, {"0": "ivr", "1": "agent", "2": "customer"})
        words[0]["w"] = "um hello is anyone there"                  # before the agent but not a prompt -> stays customer
        self.assertEqual(dsp.mark_ivr({"0": "customer", "1": "agent"}, words)["0"], "customer")

    def test_ivr_prefix_flags_any_cluster(self):
        import toneextras
        words = self._greet_words()
        roles = toneextras.word_roles(words, {"0": "customer", "1": "agent", "2": "agent"}, None, 0)
        self.assertEqual(roles[:15], ["ivr"] * 15)                  # greeting, menu, "For...", transferred, hold music
        self.assertEqual(roles[15:], ["agent", "agent", "customer"])  # first real agent word onwards untouched
        self.assertNotIn("ivr", toneextras.word_roles(words, {"0": "customer"}, None, 0))   # no agent -> nothing flagged
        t = score.transcript_text(words, {"0": "customer", "1": "agent", "2": "agent"}, roles)
        self.assertTrue(t.startswith("[IVR] Thank you for calling")); self.assertIn("[Speaker 3 - agent] Insurance", t)

    # ---- per-word channel roles / per-call agent channel ----
    def _call_words(self):
        """IVR on ch0, then Pat on ch0, then Alex on ch1 (agent = ch1); 1.0 s per sentence, 0.1 s steps."""
        def sent(text, t0, ch):
            ws = text.split(); return [{"w": w, "s": round(t0 + i * 0.2, 2), "e": round(t0 + i * 0.2 + 0.15, 2), "spk": 0, "_c": ch} for i, w in enumerate(ws)]
        ws = (sent("Thank you for calling Example, press one for sales.", 0, 0) + sent("Example Support Office, this is Pat.", 3, 0)
              + sent("Hey Pat, this is Alex from Example.", 6, 1) + sent("Sure, how can I help?", 9, 0))
        n = int(max(w["e"] for w in ws) / 0.1) + 2
        ch = [[-90] * n, [-90] * n]
        for w in ws:
            for i in range(int(w["s"] / 0.1), int(w["e"] / 0.1) + 1):
                ch[w["_c"]][i] = -20
        for w in ws: del w["_c"]
        return ws, {"step": 0.1, "ch": ch}

    def test_word_channels_and_roles(self):
        import toneextras
        ws, en = self._call_words()
        chs = toneextras.word_channels(ws, en)
        self.assertEqual(chs[:3], [0, 0, 0])
        i = next(k for k, w in enumerate(ws) if w["w"] == "Alex")
        self.assertEqual(chs[i], 1)
        w4 = [{"w": "a", "s": 0.0, "e": 0.3}, {"w": "b", "s": 0.3, "e": 0.6}, {"w": "c", "s": 0.6, "e": 0.9}, {"w": "d", "s": 0.9, "e": 1.2}]
        solo4 = {"step": 0.1, "ch": [[-20] * 3 + [-90] * 3 + [-20] * 6, [-90] * 3 + [-20] * 3 + [-90] * 6]}
        self.assertEqual(toneextras.word_channels(w4, solo4), [0, 0, 0, 0])      # isolated flip smoothed
        self.assertIsNone(toneextras.word_channels(ws, {"step": 0.1, "ch": [en["ch"][0]]}))
        roles = toneextras.roles_from_channels(ws, chs, 1)
        txt = {}
        for w, r in zip(ws, roles): txt.setdefault(r, []).append(w["w"])
        self.assertEqual(" ".join(txt["ivr"]), "Thank you for calling Example, press one for sales.")
        self.assertEqual(txt["customer"][:3], ["Example", "Support", "Office,"]); self.assertEqual(txt["agent"][0], "Hey")
        self.assertEqual(toneextras.roles_from_channels(ws, chs, 0)[0], "agent")        # other channel order -> other roles
        smap = toneextras.apply_roles(ws, chs, 1)
        self.assertEqual(ws[0]["r"], "ivr"); self.assertEqual(ws[0]["c"], 0); self.assertEqual(toneextras.word_roles(ws, {}, None, 0)[0], "ivr")
        self.assertEqual(smap, {"0": "customer"})

    def test_detect_agent_channel_fallback(self):
        import toneextras
        ws, en = self._call_words(); chs = toneextras.word_channels(ws, en)
        ch, src, sc = toneextras.detect_agent_channel(ws, chs, "Alex Morgan (extension 214)", 0)
        self.assertEqual((ch, src), (1, "heuristic"))
        chs_flip = [1 - c for c in chs]
        self.assertEqual(toneextras.detect_agent_channel(ws, chs_flip, "Alex Morgan", 1)[:2], (0, "heuristic"))
        sh = [{"w": w, "s": i * 0.3, "e": i * 0.3 + 0.2} for i, w in enumerate("Hi is Pat available it's Sam at Example Co".split())]
        self.assertEqual(toneextras.detect_agent_channel(sh, [1] * len(sh), "Sam Miller", 0)[:2], (1, "heuristic"))
        self.assertEqual(toneextras.detect_agent_channel(sh[:3], [0, 0, 0], "Sam Miller", 1)[:2], (1, "settings"))   # no evidence -> settings

    def test_score_channel_mode_prompt_and_agent_channel(self):
        import toneextras
        ws, en = self._call_words(); tr = {"words": ws, "speaker_map": {}, "text": " ".join(w["w"] for w in ws)}
        seen = {}
        def chat(content):
            def f(k, body): seen["body"] = body; return {"choices": [{"message": {"content": json.dumps(content)}}], "usage": {}}
            return f
        good = dict(self.GOOD, sentiment=[], agent_channel=1)
        res, flags, total, _ = score.score_call({"duration_s": 20}, tr, self.QN, "m", "k", chat(good), en, 0, "Alex Morgan (extension 214)")
        body = seen["body"]; user = body["messages"][1]["content"]
        self.assertIn("[ch0] Thank you for calling", user); self.assertIn("[ch1] Hey Pat", user); self.assertNotIn("[Agent]", user)
        self.assertIn("Alex Morgan (extension 214)", body["messages"][0]["content"])
        sch = body["response_format"]["json_schema"]["schema"]
        self.assertIn("agent_channel", sch["required"]); self.assertEqual(sch["properties"]["agent_channel"]["enum"], [0, 1])
        self.assertEqual(res["_agent"], {"channel": 1, "source": "llm"}); self.assertNotIn("agent_channel", res); self.assertEqual(total, 100.0)
        for bad in (2, "1", None, True):
            res, flags, total, _ = score.score_call({"duration_s": 20}, tr, self.QN, "m", "k", chat(dict(good, agent_channel=bad)), en, 0, "Alex Morgan")
            self.assertEqual(total, 100.0)                                   # a bad agent_channel never drops the score
            self.assertEqual(res["_agent"], {"channel": 1, "source": "heuristic"}); self.assertIn("invalid_agent_channel", [f["type"] for f in flags])
        res, flags, total, _ = score.score_call({"duration_s": 20}, tr, self.QN, "m", "k", chat({k: v for k, v in good.items() if k != "agent_channel"}), en, 0, "Alex Morgan")
        self.assertEqual((total, res["_agent"]["channel"]), (100.0, 1))
        man = dict(tr, agent_channel=1, agent_channel_source="manual")      # known channel: roles labelled directly, nothing asked
        score.score_call({"duration_s": 20}, man, self.QN, "m", "k", chat(self.GOOD), en, 0)
        self.assertIn("[IVR] Thank you for calling", seen["body"]["messages"][1]["content"])
        self.assertNotIn("agent_channel", seen["body"]["response_format"]["json_schema"]["schema"]["required"])

    def test_agent_channel_setting_modes(self):
        self.assertEqual([common.manual_channel(v) for v in (-1, "-1", None, 0, "1", 1, 2, "x")], [None, None, None, 0, 1, 1, None, None])
        self.assertEqual([common.channel_default(v) for v in (-1, None, 0, 1)], [0, 0, 0, 1])      # never negative: chans[-1] would be channel 1

    def test_score_guidance_in_prompt(self):
        qn = {"questions": [dict(self.QN["questions"][0], guidance="Look for the company name."), self.QN["questions"][1]]}
        body = score.build_body("m", qn, "t")
        u = body["messages"][1]["content"]
        self.assertIn("Scoring guidance: Look for the company name.", u); self.assertEqual(u.count("Scoring guidance"), 1)

    def test_score_rules_in_prompt(self):
        body = score.build_body("m", self.QN, "t")
        sysm = body["messages"][0]["content"]
        for frag in ("VERBATIM", "applicable=false", "answer 1 only when", "4 = names the customer's concern and reassures"):
            self.assertIn(frag, sysm)
        props = body["response_format"]["json_schema"]["schema"]["properties"]["answers"]["items"]
        self.assertEqual(props["required"][-1], "answer")                # evidence and reason are written before the answer
        self.assertEqual(set(props["required"]), set(props["properties"]))

    def test_agent_channel_arbitration(self):
        ws, en = self._call_words(); tr = {"words": ws, "speaker_map": {}, "text": " ".join(w["w"] for w in ws)}
        calls = []
        def chat(first, arb):
            def f(k, body):
                name = body["response_format"]["json_schema"]["name"]
                calls.append((name, "[Agent]" in body["messages"][-1]["content"]))
                c = {"agent_channel": arb, "reason": "r"} if name == "agent_channel" else dict(self.GOOD, sentiment=[], agent_channel=first)
                return {"choices": [{"message": {"content": json.dumps(c)}}], "usage": {"prompt_tokens": 10, "completion_tokens": 2, "cost": 0.001}}
            return f
        # scoring says 0 (wrong, the heuristic sees 1); the plain question says 1 -> scored again with roles known
        res, flags, total, usage = score.score_call({"duration_s": 20}, tr, self.QN, "m", "k", chat(0, 1), en, 0, "Alex Morgan (extension 214)")
        self.assertEqual(res["_agent"], {"channel": 1, "source": "llm"}); self.assertEqual(total, 100.0)
        self.assertEqual(calls, [("call_score", False), ("agent_channel", False), ("call_score", True)])
        self.assertEqual(usage["prompt_tokens"], 30); self.assertAlmostEqual(usage["cost"], 0.003)
        self.assertIn("agent_channel_arbitrated", [f["type"] for f in flags])
        calls.clear()       # the arbiter confirms the scoring answer -> kept, no second scoring
        res, flags, total, _ = score.score_call({"duration_s": 20}, tr, self.QN, "m", "k", chat(0, 0), en, 0, "Alex Morgan")
        self.assertEqual(res["_agent"]["channel"], 0); self.assertEqual([c[0] for c in calls], ["call_score", "agent_channel"])
        calls.clear()       # scoring agrees with the heuristic -> no arbitration
        score.score_call({"duration_s": 20}, tr, self.QN, "m", "k", chat(1, 0), en, 0, "Alex Morgan")
        self.assertEqual([c[0] for c in calls], ["call_score"])

    def test_lead_glitch_and_bracket_ivr(self):
        import toneextras
        txt = ("Thank you for calling Example Business Solutions. Please listen carefully. Press one for support. This call may be recorded for "
               "quality purposes. [on-hold music] Example Support Office, this is Pat. Can I help you? Hey, Pat, this is A.").split()
        ws = [{"w": w, "s": round(i * 0.4, 2), "e": round(i * 0.4 + 0.3, 2), "spk": 0} for i, w in enumerate(txt)]
        chs = [1] * 4 + [0] * (len(ws) - 4 - 5) + [1] * 5                       # "Thank you for calling" glitches onto the agent channel
        roles = toneextras.roles_from_channels(ws, chs, 1)
        self.assertEqual(roles[:24], ["ivr"] * 24)                              # prompt, recording notice and [on-hold music]
        self.assertEqual(set(roles[24:34]), {"customer"}); self.assertEqual(set(roles[-5:]), {"agent"})
        ok = [{"w": w, "s": i * 0.4, "e": i * 0.4 + 0.3} for i, w in enumerate("Thank you for calling our company this is Sam. Hi Sam".split())]
        self.assertEqual(toneextras.roles_from_channels(ok, [1] * 4 + [1] * 4 + [0] * 2, 1)[0], "agent")   # a real inbound greeting stays agent

    def test_internal_numbers_last10(self):
        import classify
        nums = classify.number_set("15551234567, 5551234567\n+1 (555) 123-4567")
        self.assertEqual(nums, {"5551234567"})
        self.assertTrue(classify.number_match(nums, "15559998888", "+1 (555) 123-4567"))
        self.assertFalse(classify.number_match(nums, "15559998888", "211", ""))
        self.assertEqual(classify.number_set(""), set())

    def test_alert_rules(self):
        import alerts
        call = {"status": "done", "internal": False, "duration_s": 120}
        sc = {"grade": "F", "total_score": 40}; ins = {"resolved": "no"}
        r = alerts.evaluate(call, sc, ins, {"customer_overall": -0.7}, [{"name": "Complaint", "alert": True, "match_count": 2}, {"name": "Billing", "alert": False}])
        self.assertEqual(sorted(r), ["alert_category", "low_score", "negative_customer", "unresolved_negative"])
        self.assertEqual([c["name"] for c in r["alert_category"]["categories"]], ["Complaint"])
        self.assertEqual(alerts.evaluate(call, {"grade": "B", "total_score": 85}, {"resolved": "yes"}, {"customer_overall": -0.5}, []), {})
        self.assertEqual(sorted(alerts.evaluate(call, None, ins, {"customer_overall": -0.4}, [])), ["unresolved_negative"])
        for bad in (dict(call, internal=True), dict(call, duration_s=59), dict(call, status="skipped")):
            self.assertEqual(alerts.evaluate(bad, sc, ins, {"customer_overall": -3}, []), {})

    def test_path_guard(self):
        self.assertTrue(common.safe_under_root("/var/lib/pbx_call_intel/d/x.mp3"))
        for p in ("/usr/local/freeswitch/recordings/x.mp3", "/var/lib/pbx_call_intel/../x", "/var/lib/pbx_call_intelx/a", "", None):
            self.assertFalse(common.safe_under_root(p), p)


class V(unittest.TestCase):
    def tone(self, f0, n=16000 * 6, seed=0):
        import numpy as np
        r = np.random.RandomState(seed); t = np.arange(n) / 16000.0
        x = sum(np.sin(2 * np.pi * f0 * k * t) / k for k in range(1, 12)) * (0.5 + 0.5 * np.sin(2 * np.pi * 3 * t) ** 2)
        return (0.3 * x + 0.01 * r.randn(n)).astype("float32")

    def test_shape_norm_bytes(self):
        import numpy as np, voiceprint
        v = voiceprint.voiceprint(self.tone(120))
        self.assertEqual(v.shape, (voiceprint.DIMS,))
        self.assertAlmostEqual(float(np.linalg.norm(v)), 1.0, places=5)
        self.assertTrue(np.allclose(voiceprint.from_bytes(voiceprint.to_bytes(v)), v))

    def test_similarity(self):
        import voiceprint
        a, b, c = (voiceprint.voiceprint(self.tone(120, seed=1)), voiceprint.voiceprint(self.tone(120, seed=2)), voiceprint.voiceprint(self.tone(220, seed=3)))
        self.assertGreater(voiceprint.cosine(a, b), voiceprint.cosine(a, c))

    def test_silence_none(self):
        import numpy as np, voiceprint
        self.assertIsNone(voiceprint.voiceprint(np.zeros(16000 * 5, dtype="float32")))
        self.assertIsNone(voiceprint.voiceprint(np.zeros(100, dtype="float32")))


if __name__ == "__main__":
    unittest.main(verbosity=1)


class AgentLabel(unittest.TestCase):
    @staticmethod
    def W(agent, cust="", t0=1.0):
        out = [{"w": x, "r": "agent", "s": t0 + i * .2} for i, x in enumerate(agent.split())]
        return out + [{"w": x, "r": "customer", "s": t0 + 3 + i * .2} for i, x in enumerate(cust.split())]

    STAFF = ["Alex Morgan", "Sam Miller", "Chris Evans", "Fred Stone", "Taylor Reed", "Megan Lane"]

    def lab(self, a, c="", ext="Alex Morgan"):
        import agent_label
        return agent_label.agent_label(self.W(a, c), ext, self.STAFF)

    def test_unknown_spoken_is_neutral(self):
        r = self.lab("Hi, this is Kelly.", "Hey, Kelly. This is Steve from our company.")
        self.assertEqual((r["label"], r["source"], r["spoken"]), ("Agent", "neutral", "kelly"))

    def test_customer_intro_never_agent(self):
        r = self.lab("Thanks for calling.", "Hi this is Pat")
        self.assertEqual((r["label"], r["source"]), ("Alex Morgan", "extension"))

    def test_other_staff(self):
        r = self.lab("Example Co, Sam speaking. This is Sam.")
        self.assertEqual((r["label"], r["source"]), ("Sam Miller", "spoken_known"))

    def test_ext_variant_and_initial(self):
        self.assertEqual(self.lab("Hi it's Al here")["source"], "extension")
        self.assertEqual(self.lab("Hello, I'm A.")["label"], "Alex Morgan")

    def test_addressed_by_ext_name_keeps_ext(self):
        r = self.lab("This is Lee from our company.", "Hi, Alex. How are you")
        self.assertEqual((r["label"], r["source"], r["spoken"]), ("Alex Morgan", "extension", "lee"))

    def test_no_name_and_no_ext_name(self):
        self.assertEqual(self.lab("Thank you for calling, how can I help")["label"], "Alex Morgan")
        import agent_label
        self.assertEqual(agent_label.agent_label(self.W("how can I help"), "217", self.STAFF)["label"], "Agent")

    def test_stop_words(self):
        for s in ("I'm sorry", "I'm Good", "This is the", "It's Tuesday", "I am ready"):
            self.assertIsNone(__import__("agent_label").spoken_name(self.W(s)), s)
