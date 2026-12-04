python3 - <<'PY'
try:
    import pptx
    print("pptx", pptx.__version__)
except Exception as e:
    print("NO_PPTX", repr(e))
import shutil
print("libreoffice", shutil.which("libreoffice") or shutil.which("soffice"))
PY
