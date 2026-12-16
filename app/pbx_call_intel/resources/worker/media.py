"""Make OUR 16 kHz mono 16 kbps MP3 copy. The original is only ever opened for reading."""
import grp, json, os, subprocess
from common import DATA_ROOT, safe_under_root


def probe(path):
    out = subprocess.run(["ffprobe", "-v", "error", "-select_streams", "a:0", "-show_entries",
                          "stream=channels,sample_rate:format=duration", "-of", "json", path],
                         capture_output=True, text=True, check=True).stdout
    j = json.loads(out)
    return {"channels": int(j["streams"][0]["channels"]), "sample_rate": int(j["streams"][0]["sample_rate"]),
            "duration": float(j["format"]["duration"])}


def make_copy(src, domain_name, call_uuid):
    info = probe(src)
    ddir = os.path.join(DATA_ROOT, domain_name)
    os.makedirs(ddir, exist_ok=True)
    dest = os.path.join(ddir, call_uuid + ".mp3")
    if not safe_under_root(dest):
        raise RuntimeError("refusing destination outside data root")
    tmp = dest + ".part"
    subprocess.run(["ffmpeg", "-y", "-v", "error", "-i", src, "-vn", "-ac", "1", "-ar", "16000", "-b:a", "16k",
                    "-codec:a", "libmp3lame", "-f", "mp3", tmp], check=True)
    os.replace(tmp, dest)
    try:                                    # readable by the web server (www-data), nobody else
        gid = grp.getgrnam("www-data").gr_gid
        for p in (DATA_ROOT, ddir):
            os.chown(p, 0, gid); os.chmod(p, 0o750)
        os.chown(dest, 0, gid); os.chmod(dest, 0o640)
    except KeyError:
        pass
    info["dest"] = dest
    return info
