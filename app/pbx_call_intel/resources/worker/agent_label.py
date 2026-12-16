"""Agent display label (no AI). The name the agent gives in the greeting wins over a wrong extension guess:
  spoken name = a known staff member (not the extension's)  -> that person's full name   (source 'spoken_known')
  spoken name = the extension's own name / a variant        -> the extension name        (source 'extension')
  spoken name matches nobody known                          -> neutral 'Agent'           (source 'neutral')
  no spoken name                                            -> extension name, or 'Agent' (source 'extension')
A customer who addresses the agent by the extension's name ("Hi, Alex") keeps the extension name unless the spoken name is
an exact match of another staff member. Only the agent role (r == 'agent') is read for the greeting, so a customer who says
"a customer self-introduction" can never become the agent's name."""
import difflib, re
from common import q, one

NEUTRAL = "Agent"
WINDOW_S = 120.0
STOP = set("""good fine great all me you here not just my the a an this that what why how going gonna ready right sorry sure okay ok
well yes no yeah hi hello hey thanks thank please calling call speaking morning afternoon evening day today tonight again back
company organisation organization support service services help desk technical tech it customer sales billing accounting
department team center company office voicemail operator assistant manager supervisor calm glad happy trying looking getting
having doing working checking wondering afraid actually still now then so but and or if when where who which because about
monday tuesday wednesday thursday friday saturday sunday january february march april may june july august september october
november december one two three four five six seven eight nine ten sir madam mister miss mr mrs ms dr there their they we us he she
on in at to for of with from by as is are was were be been am do does did have has had can could will would should may might
let lets us uh um oh ah hmm mm mhm yep nope alright anyway its im ive ill id thats whats hows youre were weve theyre hes shes""" .split())
GREET = {"hi", "hello", "hey", "morning", "afternoon", "evening", "thanks", "thank", "you", "ok", "okay", "yes", "yeah", "sure", "great",
         "sorry", "bye", "alright", "so", "well", "oh", "perfect", "cool", "good"}
GROUPS = [{"alex", "al", "alexander", "alexandra", "lex"}, {"sam", "samuel", "sammy"}, {"chris", "christopher", "kris"},
          {"fred", "freddy", "freddie", "frederick"}, {"dan", "daniel", "danny"}, {"matt", "matthew"},
          {"mike", "michael", "mikey"}, {"bob", "bobby", "robert", "rob"}, {"jim", "james", "jimmy"},
          {"bill", "billy", "william"}, {"tom", "thomas", "tommy"}, {"dave", "david"}, {"steve", "steven", "stephen"},
          {"kate", "katherine", "katie", "catherine"}]
NOT_PERSON = re.compile(r"\d|\b(conf|test|unit|open|extension|afterhours|after[_ ]?hours|vm|ivr|page|fax|desk|room|office|line|door|"
                        r"reception|warehouse|switchboard|general|main|sales|support|ata|tech)\b", re.I)


def _norm(t):
    return re.sub(r"[^a-z]+", "", str(t).lower().replace("'", "").replace("\u2019", ""))


def _clean(t):
    return re.sub(r"^[^A-Za-z]+|[^A-Za-z]+$", "", str(t))


def _ends_sentence(t):
    return bool(re.search(r"[.,!?;:]$", str(t)))


def _name_ok(raw):
    c = _clean(raw)
    if not re.fullmatch(r"[A-Za-z][A-Za-z'\u2019-]*", c) or not c[0].isupper():
        return None
    n = _norm(c)
    if len(n) == 1:
        return n if n not in ("i", "a") else None      # pronoun / article, not an initial
    if n in STOP or len(n) < 2 or c.isupper() and len(n) > 3:
        return None
    return n


def spoken_name(words, window=WINDOW_S):
    """First confident self-introduction by the agent role in the first `window` seconds, or None."""
    toks = [str(w.get("w", "")) for w in words if w.get("r") == "agent" and float(w.get("s", 0) or 0) <= window]
    nt = [_norm(t) for t in toks]
    n = len(toks)
    for i in range(n):
        cand = None
        for pat in (("my", "name", "is"), ("my", "names"), ("this", "is"), ("its",), ("it", "is"), ("i", "am"), ("im",)):
            k = len(pat)
            if tuple(nt[i:i + k]) == pat and i + k < n:
                if pat == ("i", "am") or pat == ("im",):
                    if not (i == 0 or _ends_sentence(toks[i - 1]) or nt[i - 1] in GREET):
                        continue
                cand = _name_ok(toks[i + k])
                if cand:
                    return cand
        # "<X> here" / "<X> from <company>": X opens the sentence or follows a greeting
        if i + 1 < n and nt[i + 1] in ("here", "from") and (i == 0 or _ends_sentence(toks[i - 1]) or nt[i - 1] in GREET):
            if nt[i + 1] == "from" and not (i + 2 < n and toks[i + 2][:1].isupper()):
                continue
            cand = _name_ok(toks[i])
            if cand:
                return cand
    return None


def _first(name):
    parts = re.findall(r"[A-Za-z][A-Za-z'\u2019-]*", str(name or ""))
    return _norm(parts[0]) if parts else ""


def _group(n):
    for g in GROUPS:
        if n in g:
            return g
    return None


def match(a, b):
    """How the spoken/addressed first name `a` relates to staff first name `b`: 'exact' (same name, variant group, initial) | 'fuzzy' | None."""
    if not a or not b:
        return None
    if a == b:
        return "exact"
    g = _group(b)
    if g and a in g:
        return "exact"
    if len(a) == 1:
        return "exact" if b[0] == a else None
    if len(a) >= 4 and len(b) >= 4 and difflib.SequenceMatcher(None, a, b).ratio() >= 0.8:
        return "fuzzy"
    return None


def is_person(name):
    n = str(name or "").strip()
    return bool(_first(n)) and not NOT_PERSON.search(n)


def addressed(words, ext_first, window=180.0):
    """True when the customer role addresses the agent by a name matching the extension's ('Hi, Alex', 'Thanks, Sam')."""
    toks = [str(w.get("w", "")) for w in words if w.get("r") == "customer" and float(w.get("s", 0) or 0) <= window]
    nt = [_norm(t) for t in toks]
    for i in range(1, len(toks)):
        j = i
        if nt[i] == "you" and nt[i - 1] == "thank" and i + 1 < len(toks):
            j = i + 1
        elif nt[i - 1] not in GREET or nt[i] in GREET:
            continue
        if match(nt[j], ext_first) == "exact" and (len(nt[j]) > 1 or _clean(toks[j]).isupper()):
            return True
    return False


def agent_label(words, ext_name, staff_names):
    """-> {'label', 'source', 'spoken'}; pure function."""
    ext_name = str(ext_name or "").strip()
    ext_has = ext_name != "" and not re.fullmatch(r"[\d\s-]*", ext_name)
    default = ext_name if ext_has else NEUTRAL
    sp = spoken_name(words or [])
    if not sp:
        return {"label": default, "source": "extension", "spoken": None}
    ext_first = _first(ext_name) if ext_has else ""
    if ext_first and match(sp, ext_first):
        return {"label": default, "source": "extension", "spoken": sp}
    best, strength, seen = None, None, set()
    for full in staff_names or []:
        f = _first(full)
        if not is_person(full) or not f or f == ext_first or full in seen:
            continue
        seen.add(full)
        m = match(sp, f)
        if m == "exact" and strength != "exact":
            best, strength = full, "exact"
        elif m == "fuzzy" and strength is None:
            best, strength = full, "fuzzy"
        elif m == "exact" and strength == "exact" and len(sp) == 1:
            best = None; strength = "ambiguous"      # a lone initial that fits several people proves nothing
            break
    if strength == "ambiguous":
        best, strength = None, None
    if strength == "exact":
        return {"label": best, "source": "spoken_known", "spoken": sp}
    if ext_first and addressed(words, ext_first):
        return {"label": default, "source": "extension", "spoken": sp}
    if strength == "fuzzy":
        return {"label": best, "source": "spoken_known", "spoken": sp}
    return {"label": NEUTRAL, "source": "neutral", "spoken": sp}


# ---- DB glue -------------------------------------------------------------------------------------------------------
def ext_name(conn, call):
    r = one(conn, "select effective_caller_id_name n, description d from v_extensions where domain_uuid=%s and extension=%s limit 1",
            (call["domain_uuid"], call.get("agent_extension")))
    n = ((r or {}).get("n") or "").strip() or ((r or {}).get("d") or "").strip()
    return n


def staff(conn, domain_uuid):
    return sorted({(r["n"] or "").strip() for r in q(conn, "select effective_caller_id_name n from v_extensions where domain_uuid=%s", (domain_uuid,))
                   if is_person(r["n"])})


def apply(conn, call, tr_uuid=None):
    """Compute and store agent_label / _source / agent_spoken_name on the call's latest (or given) transcript. Returns the result dict."""
    t = one(conn, "select uuid, words from v_pbx_ci_transcripts where uuid=%s", (tr_uuid,)) if tr_uuid else \
        one(conn, "select uuid, words from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (call["uuid"],))
    if not t:
        return None
    r = agent_label(t["words"] or [], ext_name(conn, call), staff(conn, call["domain_uuid"]))
    q(conn, "update v_pbx_ci_transcripts set agent_label=%s, agent_label_source=%s, agent_spoken_name=%s where uuid=%s",
      (r["label"], r["source"], r["spoken"], t["uuid"]))
    return r
