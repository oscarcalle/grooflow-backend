"""Pruebas de la lógica pura de deploy/deploy-hostinger-sftp.py (sin red ni paramiko real).

Ejecutar: python3 tests/deploy_script_test.py
"""
import importlib.util
import os
import sys
import tempfile
import types
from pathlib import Path

sys.modules.setdefault("paramiko", types.SimpleNamespace(SSHClient=object, SFTPClient=object, RejectPolicy=object, SSHException=Exception))
ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("deploy", ROOT / "deploy" / "deploy-hostinger-sftp.py")
deploy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(deploy)

ok = fail = 0


def check(name, cond):
    global ok, fail
    if cond:
        ok += 1
        print(f"[OK] {name}")
    else:
        fail += 1
        print(f"[FALLO] {name}")


rels = ["20260101-000000", "20260102-000000", "20260103-000000", "20260104-000000"]
check("conserva activa + keep-1 recientes", deploy.releases_to_prune(rels, "20260104-000000", 3) == ["20260101-000000"])
check("nunca borra la activa aunque sea antigua", "20260101-000000" not in deploy.releases_to_prune(rels, "20260101-000000", 1))
check("keep mayor que releases no borra nada", deploy.releases_to_prune(rels, "20260104-000000", 10) == [])

check("index asset", deploy.index_asset_name('<script src="/grooflow/assets/index-AbC_1.js">') == "index-AbC_1.js")
check("no sube credenciales", deploy.should_skip("deploy/env.ssh") and deploy.should_skip("deploy/ssh.env"))
check("no sube .git", deploy.should_skip(".git/config"))
check("sube código", not deploy.should_skip("lib/grooflow_extornos.php"))
check("críticos incluyen extornos y nómina", {"backend/lib/grooflow_extornos.php", "backend/lib/grooflow_nomina_descuentos.php"} <= set(deploy.CRITICAL_RELPATHS))

with tempfile.TemporaryDirectory() as tmp:
    f = Path(tmp) / "ssh.env"
    f.write_text("SSH_HOST=h\nSSH_PASS='p=1'\n# comentario\n")
    env = deploy.load_env(f)
    check("load_env quita comillas y respeta '='", env == {"SSH_HOST": "h", "SSH_PASS": "p=1"})
    os.environ["GROOFLOW_SSH_ENV"] = str(f)
    check("GROOFLOW_SSH_ENV tiene prioridad", deploy.resolve_env_file() == f)
    os.environ["GROOFLOW_SSH_ENV"] = str(Path(tmp) / "no-existe")
    check("ruta explícita inexistente → None", deploy.resolve_env_file() is None)
    del os.environ["GROOFLOW_SSH_ENV"]

print(f"\nResultado: {ok} ok, {fail} fallos")
sys.exit(1 if fail else 0)
