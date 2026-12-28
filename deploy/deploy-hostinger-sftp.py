#!/usr/bin/env python3
"""Deploy GrooFlow frontend (dist) + grooflow-backend to Hostinger via SFTP.

Uso:
  python deploy/deploy-hostinger-sftp.py                 # deploy clásico (sobrescribe en sitio)
  python deploy/deploy-hostinger-sftp.py --atomic        # release nueva + cambio atómico de symlink
  python deploy/deploy-hostinger-sftp.py --rollback      # vuelve a la release anterior (modo atómico)
  python deploy/deploy-hostinger-sftp.py --list-releases
  python deploy/deploy-hostinger-sftp.py --backend-only  # solo grooflow-backend (modo clásico)
  python deploy/deploy-hostinger-sftp.py --trust-host    # registra la huella del servidor la 1.ª vez

Credenciales (NUNCA dentro del repositorio):
  1. Ruta en la variable GROOFLOW_SSH_ENV
  2. ~/.config/grooflow/ssh.env   (recomendado, chmod 600)
  3. deploy/env.ssh o deploy/ssh.env (legado: se avisa para moverlo)

  SSH_HOST, SSH_PORT, SSH_USER, SSH_REMOTE_DIR
  SSH_KEY_FILE=~/.ssh/grooflow_ed25519   (recomendado; SSH_KEY_PASSPHRASE opcional)
  SSH_PASS=...                           (solo si aún no hay llave)
  SSH_KNOWN_HOSTS=~/.ssh/known_hosts     (opcional)

Huella del servidor: se valida contra known_hosts (sin aceptar hosts desconocidos).
Primera vez:  ssh-keyscan -p <puerto> <host> >> ~/.ssh/known_hosts   (o --trust-host)

Guard de producción: antes de tocar archivos se actualizan la huella canónica y el respaldo
de archivos críticos (.grooflow-canonical-backup/), para que el auto-restore no revierta
este deploy a la versión anterior.
"""
from __future__ import annotations

import argparse
import json
import os
import posixpath
import stat
import subprocess
import sys
import time
from datetime import datetime, timezone
from pathlib import Path

import paramiko

BACKEND_ROOT = Path(__file__).resolve().parents[1]
WORKSPACE = BACKEND_ROOT.parent
FRONTEND_ROOT = WORKSPACE / "GrooFlow"
FRONTEND_DIST = FRONTEND_ROOT / "dist"
API_GATEWAY = BACKEND_ROOT / "deploy" / "hostinger-grooflow-api"
CANONICAL_PREPEND = BACKEND_ROOT / "deploy" / "canonical-prepend.php"

LEGACY_ENV_FILES = [BACKEND_ROOT / "deploy" / "env.ssh", BACKEND_ROOT / "deploy" / "ssh.env"]
USER_ENV_FILE = Path.home() / ".config" / "grooflow" / "ssh.env"

RELEASES_DIR = ".grooflow-releases"
CANONICAL_BACKUP_DIR = ".grooflow-canonical-backup"
FINGERPRINT_NAME = ".grooflow-canonical.json"
KEEP_RELEASES_DEFAULT = 5

# Archivos que el guard (lib/grooflow_deploy_guard.php y canonical-prepend.php) restaura
# si detecta deriva. Se copian al respaldo canónico en cada deploy.
CRITICAL_RELPATHS = [
    "frontend/index.html",
    "backend/public/index.php",
    "backend/lib/grooflow_menu.php",
    "backend/lib/grooflow_menu_permissions.php",
    "backend/lib/grooflow_schema.php",
    "backend/lib/grooflow_postgrados.php",
    "backend/lib/grooflow_extornos.php",
    "backend/lib/grooflow_nomina_descuentos.php",
    "backend/lib/grooflow_firmas.php",
    "backend/lib/grooflow_descuentos_clinica.php",
    "backend/lib/grooflow_descansos.php",
    "backend/lib/grooflow_descansos_calc.php",
    "backend/lib/grooflow_deploy_guard.php",
    "backend/lib/grooflow_paths.php",
]

BACKEND_EXCLUDE = {
    ".git",
    ".env",
    ".env.local",
    "deploy/ssh.env",
    "deploy/env.ssh",
}


# ─── credenciales ──────────────────────────────────────────────────────────────


def load_env(path: Path) -> dict[str, str]:
    data: dict[str, str] = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, value = line.split("=", 1)
        data[key.strip()] = value.strip().strip('"').strip("'")
    return data


def resolve_env_file() -> Path | None:
    explicit = os.environ.get("GROOFLOW_SSH_ENV", "").strip()
    if explicit:
        p = Path(explicit).expanduser()
        return p if p.is_file() else None
    if USER_ENV_FILE.is_file():
        return USER_ENV_FILE
    for legacy in LEGACY_ENV_FILES:
        if legacy.is_file():
            print(
                f"AVISO: credenciales dentro del proyecto ({legacy}). Muévelas fuera:\n"
                f"  mkdir -p {USER_ENV_FILE.parent} && mv {legacy} {USER_ENV_FILE} && chmod 600 {USER_ENV_FILE}",
                file=sys.stderr,
            )
            return legacy
    return None


def warn_insecure_permissions(path: Path) -> None:
    try:
        mode = path.stat().st_mode
    except OSError:
        return
    if os.name == "posix" and mode & (stat.S_IRWXG | stat.S_IRWXO):
        print(f"AVISO: {path} es legible por otros usuarios. Ejecuta: chmod 600 {path}", file=sys.stderr)


# ─── conexión ──────────────────────────────────────────────────────────────────


def connect(env: dict[str, str], trust_host: bool) -> paramiko.SSHClient:
    host = env["SSH_HOST"]
    port = int(env.get("SSH_PORT", "22"))
    user = env["SSH_USER"]
    known_hosts = Path(env.get("SSH_KNOWN_HOSTS", "~/.ssh/known_hosts")).expanduser()

    client = paramiko.SSHClient()
    if known_hosts.is_file():
        client.load_host_keys(str(known_hosts))
    client.load_system_host_keys()
    # Nunca aceptar en silencio una huella desconocida o cambiada (MITM).
    client.set_missing_host_key_policy(paramiko.RejectPolicy())

    key_file = env.get("SSH_KEY_FILE", "").strip()
    kwargs: dict = {"hostname": host, "port": port, "username": user, "timeout": 30, "allow_agent": True}
    if key_file:
        kwargs["key_filename"] = str(Path(key_file).expanduser())
        if env.get("SSH_KEY_PASSPHRASE"):
            kwargs["passphrase"] = env["SSH_KEY_PASSPHRASE"]
        kwargs["look_for_keys"] = False
    elif env.get("SSH_PASS"):
        print("AVISO: autenticación por contraseña. Recomendado: llave ed25519 (SSH_KEY_FILE).", file=sys.stderr)
        kwargs["password"] = env["SSH_PASS"]
        kwargs["look_for_keys"] = False
    else:
        raise SystemExit("Define SSH_KEY_FILE (recomendado) o SSH_PASS en el archivo de credenciales.")

    if trust_host:
        record_host_key(host, port, known_hosts)
        client.load_host_keys(str(known_hosts))

    print(f"==> Conectando a {user}@{host}:{port}")
    try:
        client.connect(**kwargs)
    except paramiko.SSHException as exc:
        if "not found in known_hosts" in str(exc) or "Server" in str(exc) and "not found" in str(exc):
            raise SystemExit(
                f"Huella SSH de {host}:{port} desconocida. Verifícala con Hostinger y regístrala:\n"
                f"  ssh-keyscan -p {port} {host} >> {known_hosts}\n"
                f"o vuelve a ejecutar con --trust-host."
            ) from exc
        raise
    return client


def record_host_key(host: str, port: int, known_hosts: Path) -> None:
    transport = paramiko.Transport((host, port))
    try:
        transport.start_client(timeout=30)
        key = transport.get_remote_server_key()
    finally:
        transport.close()
    fp = ":".join(f"{b:02x}" for b in key.get_fingerprint())
    print(f"==> Huella del servidor {host}:{port} ({key.get_name()}): MD5 {fp}")
    known_hosts.parent.mkdir(parents=True, exist_ok=True)
    hk = paramiko.HostKeys(str(known_hosts)) if known_hosts.is_file() else paramiko.HostKeys()
    entry = host if port == 22 else f"[{host}]:{port}"
    hk.add(entry, key.get_name(), key)
    hk.save(str(known_hosts))
    print(f"    registrada en {known_hosts}")


def run(client: paramiko.SSHClient, cmd: str) -> tuple[int, str]:
    _, stdout, stderr = client.exec_command(cmd, timeout=120)
    code = stdout.channel.recv_exit_status()
    return code, (stdout.read() + stderr.read()).decode("utf-8", errors="replace").strip()


def sh_quote(value: str) -> str:
    return "'" + value.replace("'", "'\\''") + "'"


# ─── subida ───────────────────────────────────────────────────────────────────


def should_skip(rel: str) -> bool:
    parts = Path(rel).parts
    if parts and parts[0] == ".git":
        return True
    if rel.replace("\\", "/") in BACKEND_EXCLUDE:
        return True
    return rel.endswith(".log")


def ensure_dir(sftp: paramiko.SFTPClient, remote: str) -> None:
    try:
        sftp.stat(remote)
    except OSError:
        parent = posixpath.dirname(remote)
        if parent and parent != remote:
            ensure_dir(sftp, parent)
        sftp.mkdir(remote)


def put_file(sftp: paramiko.SFTPClient, local: Path, remote: str) -> None:
    try:
        sftp.put(str(local), remote)
    except PermissionError:
        # El guard deja en 0444 los archivos que restaura: habilitar escritura y reintentar.
        sftp.chmod(remote, 0o644)
        sftp.put(str(local), remote)


def upload_dir(sftp: paramiko.SFTPClient, local: Path, remote: str, skip=should_skip) -> int:
    count = 0
    for root, dirs, files in os.walk(local):
        rel_root = Path(root).relative_to(local)
        rel_root_posix = rel_root.as_posix()
        remote_root = remote if rel_root_posix == "." else f"{remote}/{rel_root_posix}"
        ensure_dir(sftp, remote_root)
        dirs[:] = [d for d in dirs if not skip((rel_root / d).as_posix())]
        for name in files:
            rel = (rel_root / name).as_posix()
            if skip(rel):
                continue
            put_file(sftp, Path(root) / name, f"{remote_root}/{name}")
            count += 1
    return count


def upload_api_gateway(sftp: paramiko.SFTPClient, remote_frontend: str) -> None:
    remote_api = f"{remote_frontend}/api"
    ensure_dir(sftp, remote_api)
    for name in (".htaccess", "index.php"):
        local = API_GATEWAY / name
        if local.exists():
            put_file(sftp, local, f"{remote_api}/{name}")
            print(f"    api/{name}")


def normalize_html(text: str) -> str:
    # Hostinger/SFTP a veces altera CR/LF; comparar sin retornos de carro.
    return text.replace("\r\n", "\n").replace("\r", "\n").strip()


def html_bundle_token(text: str) -> str | None:
    for line in normalize_html(text).splitlines():
        if "index-" in line and ".js" in line:
            return line.strip()
    return None


def index_asset_name(html: str) -> str | None:
    import re

    m = re.search(r"assets/(index-[A-Za-z0-9_-]+\.js)", html)
    return m.group(1) if m else None


def remote_text(sftp: paramiko.SFTPClient, remote: str) -> str:
    with sftp.open(remote) as handle:
        return handle.read().decode("utf-8", errors="replace")


def prune_remote_assets(sftp: paramiko.SFTPClient, local_dist: Path, remote_frontend: str) -> int:
    """Elimina assets en el servidor que ya no están en el build local."""
    local_assets = local_dist / "assets"
    if not local_assets.is_dir():
        return 0
    keep = {f"assets/{p.name}" for p in local_assets.iterdir() if p.is_file()}
    remote_assets = f"{remote_frontend}/assets"
    removed = 0
    try:
        for entry in sftp.listdir_attr(remote_assets):
            rel = f"assets/{entry.filename}"
            if rel in keep:
                continue
            sftp.remove(f"{remote_assets}/{entry.filename}")
            removed += 1
            print(f"    eliminado asset obsoleto: {entry.filename}")
    except OSError as exc:
        print(f"    aviso prune assets: {exc}", file=sys.stderr)
    return removed


def verify_index_html(sftp: paramiko.SFTPClient, local: Path, remote: str) -> bool:
    local_tok = html_bundle_token(local.read_text(encoding="utf-8"))
    for _ in range(2):
        put_file(sftp, local, remote)
        remote_index = normalize_html(remote_text(sftp, remote))
        if remote_index == normalize_html(local.read_text(encoding="utf-8")):
            return True
        # Misma entrada de bundle = deploy válido pese a CR/LF del servidor.
        if local_tok and local_tok == html_bundle_token(remote_index):
            return True
    return False


# ─── guard canónico ───────────────────────────────────────────────────────────


def git_head(repo: Path) -> str | None:
    try:
        out = subprocess.run(["git", "-C", str(repo), "rev-parse", "--short", "HEAD"], capture_output=True, text=True, timeout=10)
        return out.stdout.strip() or None
    except (OSError, subprocess.SubprocessError):
        return None


def bless_canonical(
    sftp: paramiko.SFTPClient,
    remote_base: str,
    sources: dict[str, Path | str],
    index_html: str,
    release: str | None,
) -> None:
    """Actualiza respaldo + huella canónica para que el guard acepte este deploy.

    sources: relpath canónico → Path local (deploy) o ruta remota (rollback).
    """
    backup = f"{remote_base}/{CANONICAL_BACKUP_DIR}"
    ensure_dir(sftp, backup)
    copied = 0
    for rel, src in sources.items():
        target = f"{backup}/{rel}"
        ensure_dir(sftp, posixpath.dirname(target))
        try:
            if isinstance(src, Path):
                if not src.is_file():
                    continue
                put_file(sftp, src, target)
            else:
                with sftp.open(src, "rb") as fh:
                    data = fh.read()
                try:
                    sftp.chmod(target, 0o644)
                except OSError:
                    pass
                with sftp.open(target, "wb") as out:
                    out.write(data)
            copied += 1
        except OSError as exc:
            print(f"    aviso respaldo canónico {rel}: {exc}", file=sys.stderr)

    if CANONICAL_PREPEND.is_file() and release != "rollback":
        put_file(sftp, CANONICAL_PREPEND, f"{backup}/prepend.php")

    fp_remote = f"{backup}/{FINGERPRINT_NAME}"
    try:
        current = json.loads(remote_text(sftp, fp_remote))
        if not isinstance(current, dict):
            current = {}
    except (OSError, ValueError):
        current = {}
    current.update(
        {
            "indexAsset": index_asset_name(index_html) or current.get("indexAsset", ""),
            "deployedAt": datetime.now(timezone.utc).isoformat(timespec="seconds"),
            "backend": git_head(BACKEND_ROOT) if release != "rollback" else current.get("backend"),
            "frontend": git_head(FRONTEND_ROOT) if release != "rollback" else current.get("frontend"),
            "release": release,
        }
    )
    payload = json.dumps(current, ensure_ascii=False, indent=2).encode("utf-8")
    with sftp.open(fp_remote, "wb") as out:
        out.write(payload)
    print(f"    huella canónica: {current['indexAsset']} · {copied} archivos críticos respaldados")


def local_critical_sources() -> dict[str, Path]:
    out: dict[str, Path] = {}
    for rel in CRITICAL_RELPATHS:
        if rel.startswith("frontend/"):
            out[rel] = FRONTEND_DIST / rel[len("frontend/"):]
        else:
            out[rel] = BACKEND_ROOT / rel[len("backend/"):]
    return out


def write_frontend_fingerprint(sftp: paramiko.SFTPClient, remote_base: str, remote_frontend: str) -> None:
    src = f"{remote_base}/{CANONICAL_BACKUP_DIR}/{FINGERPRINT_NAME}"
    with sftp.open(src, "rb") as fh:
        data = fh.read()
    with sftp.open(f"{remote_frontend}/{FINGERPRINT_NAME}", "wb") as out:
        out.write(data)


# ─── modo atómico ─────────────────────────────────────────────────────────────


def is_symlink(sftp: paramiko.SFTPClient, path: str) -> bool:
    try:
        return stat.S_ISLNK(sftp.lstat(path).st_mode)
    except OSError:
        return False


def current_release(sftp: paramiko.SFTPClient, remote_base: str) -> str | None:
    link = f"{remote_base}/grooflow-backend"
    if not is_symlink(sftp, link):
        return None
    target = sftp.readlink(link) or ""
    parts = target.rstrip("/").split("/")
    return parts[-2] if len(parts) >= 2 else None


def list_releases(sftp: paramiko.SFTPClient, remote_base: str) -> list[str]:
    try:
        names = [e.filename for e in sftp.listdir_attr(f"{remote_base}/{RELEASES_DIR}") if stat.S_ISDIR(e.st_mode)]
    except OSError:
        return []
    return sorted(names)


def switch_symlinks(client: paramiko.SSHClient, sftp: paramiko.SFTPClient, remote_base: str, release: str) -> None:
    """Apunta grooflow y grooflow-backend a la release. Reemplazo atómico (rename sobre el symlink)."""
    for name in ("grooflow-backend", "grooflow"):
        link = f"{remote_base}/{name}"
        target = f"{RELEASES_DIR}/{release}/{name}"
        if not is_symlink(sftp, link):
            try:
                sftp.lstat(link)
                # Primera migración: el directorio real pasa a ser la release «legacy».
                legacy = f"{remote_base}/{RELEASES_DIR}/legacy-{release}"
                ensure_dir(sftp, legacy)
                sftp.rename(link, f"{legacy}/{name}")
                print(f"    {name}/ existente movido a {RELEASES_DIR}/legacy-{release}/{name} (rollback posible)")
            except OSError:
                pass
        tmp = f"{link}.swap-{int(time.time())}"
        code, out = run(client, f"cd {sh_quote(remote_base)} && ln -sfn {sh_quote(target)} {sh_quote(posixpath.basename(tmp))} && mv -Tf {sh_quote(posixpath.basename(tmp))} {sh_quote(name)}")
        if code != 0:
            # Sin shell: symlink + posix-rename por SFTP (también atómico en OpenSSH).
            print(f"    exec no disponible ({out[:80]}); usando SFTP posix-rename", file=sys.stderr)
            sftp.symlink(target, tmp)
            sftp.posix_rename(tmp, link)
        print(f"    {name} → {target}")


def releases_to_prune(releases: list[str], current: str | None, keep: int) -> list[str]:
    """Conserva la release activa + las (keep-1) más recientes; devuelve el resto (más antiguas primero)."""
    others = sorted(r for r in releases if r != current)
    keep_others = max(keep - 1, 0)
    return others[: len(others) - keep_others] if keep_others else others


def prune_releases(client: paramiko.SSHClient, sftp: paramiko.SFTPClient, remote_base: str, keep: int) -> None:
    old = releases_to_prune(list_releases(sftp, remote_base), current_release(sftp, remote_base), keep)
    for rel in old:
        path = f"{remote_base}/{RELEASES_DIR}/{rel}"
        code, out = run(client, f"rm -rf {sh_quote(path)}")
        print(f"    release antigua eliminada: {rel}" if code == 0 else f"    aviso: no se pudo borrar {rel}: {out[:120]}")


def seed_previous_assets(client: paramiko.SSHClient, remote_base: str, prev: str | None, release_frontend: str) -> None:
    """Copia los assets de la release anterior: pestañas abiertas con el index viejo siguen cargando chunks."""
    if not prev:
        prev_assets = f"{remote_base}/grooflow/assets"
    else:
        prev_assets = f"{remote_base}/{RELEASES_DIR}/{prev}/grooflow/assets"
    run(client, f"mkdir -p {sh_quote(release_frontend + '/assets')} && cp -pn {sh_quote(prev_assets)}/* {sh_quote(release_frontend + '/assets/')} 2>/dev/null || true")


# ─── flujos ───────────────────────────────────────────────────────────────────


def deploy_classic(sftp: paramiko.SFTPClient, remote_base: str, backend_only: bool) -> int:
    remote_backend = f"{remote_base}/grooflow-backend"
    remote_frontend = f"{remote_base}/grooflow"
    ensure_dir(sftp, remote_backend)

    index_local = FRONTEND_DIST / "index.html"
    print("==> Actualizando huella y respaldo canónico (guard)")
    sources = local_critical_sources()
    if backend_only:
        sources = {k: v for k, v in sources.items() if k.startswith("backend/")}
        try:
            index_html = remote_text(sftp, f"{remote_frontend}/index.html")
        except OSError:
            index_html = ""
    else:
        index_html = index_local.read_text(encoding="utf-8")
    bless_canonical(sftp, remote_base, sources, index_html, release=None)
    if not backend_only:
        ensure_dir(sftp, remote_frontend)
        write_frontend_fingerprint(sftp, remote_base, remote_frontend)

    print(f"==> Subiendo backend -> {remote_backend}")
    print(f"    {upload_dir(sftp, BACKEND_ROOT, remote_backend)} archivos")
    if backend_only:
        return 0

    ensure_dir(sftp, remote_frontend)
    print(f"==> Subiendo frontend -> {remote_frontend}")
    print(f"    {upload_dir(sftp, FRONTEND_DIST, remote_frontend, skip=lambda _: False)} archivos")
    print("==> Limpiando assets obsoletos en servidor")
    print(f"    {prune_remote_assets(sftp, FRONTEND_DIST, remote_frontend)} eliminados")
    print("==> Configurando gateway API /grooflow/api")
    upload_api_gateway(sftp, remote_frontend)

    print("==> Verificando index.html")
    if not verify_index_html(sftp, index_local, f"{remote_frontend}/index.html"):
        print("ERROR: index.html en servidor no coincide con el build local", file=sys.stderr)
        return 1
    return 0


def deploy_atomic(client: paramiko.SSHClient, sftp: paramiko.SFTPClient, remote_base: str, keep: int) -> int:
    release = datetime.now(timezone.utc).strftime("%Y%m%d-%H%M%S")
    rel_root = f"{remote_base}/{RELEASES_DIR}/{release}"
    rel_backend = f"{rel_root}/grooflow-backend"
    rel_frontend = f"{rel_root}/grooflow"
    prev = current_release(sftp, remote_base)

    print(f"==> Preparando release {release} (actual: {prev or 'clásica'})")
    ensure_dir(sftp, rel_backend)
    ensure_dir(sftp, rel_frontend)
    seed_previous_assets(client, remote_base, prev, rel_frontend)
    print(f"    backend: {upload_dir(sftp, BACKEND_ROOT, rel_backend)} archivos")
    print(f"    frontend: {upload_dir(sftp, FRONTEND_DIST, rel_frontend, skip=lambda _: False)} archivos")
    upload_api_gateway(sftp, rel_frontend)

    index_local = FRONTEND_DIST / "index.html"
    remote_index = remote_text(sftp, f"{rel_frontend}/index.html")
    if html_bundle_token(remote_index) != html_bundle_token(index_local.read_text(encoding="utf-8")):
        print("ERROR: index.html de la release no coincide con el build local; no se activa.", file=sys.stderr)
        return 1

    print("==> Actualizando huella y respaldo canónico (guard)")
    bless_canonical(sftp, remote_base, local_critical_sources(), index_local.read_text(encoding="utf-8"), release=release)
    write_frontend_fingerprint(sftp, remote_base, rel_frontend)

    print("==> Activando release (cambio atómico de symlink)")
    switch_symlinks(client, sftp, remote_base, release)
    prune_releases(client, sftp, remote_base, keep)
    print(f"    rollback: python deploy/deploy-hostinger-sftp.py --rollback")
    return 0


def rollback(client: paramiko.SSHClient, sftp: paramiko.SFTPClient, remote_base: str, to: str | None) -> int:
    releases = list_releases(sftp, remote_base)
    current = current_release(sftp, remote_base)
    if not releases or current is None:
        print("No hay releases atómicas para volver atrás.", file=sys.stderr)
        return 1
    if to:
        if to not in releases:
            print(f"Release {to} no existe. Disponibles: {', '.join(releases)}", file=sys.stderr)
            return 1
        target = to
    else:
        older = [r for r in releases if r < current]
        if not older:
            print(f"No hay release anterior a {current}.", file=sys.stderr)
            return 1
        target = older[-1]
    rel_root = f"{remote_base}/{RELEASES_DIR}/{target}"
    print(f"==> Rollback {current} → {target}")
    sources: dict[str, Path | str] = {}
    for rel in CRITICAL_RELPATHS:
        side, sub = rel.split("/", 1)
        sources[rel] = f"{rel_root}/{'grooflow' if side == 'frontend' else 'grooflow-backend'}/{sub}"
    index_html = remote_text(sftp, f"{rel_root}/grooflow/index.html")
    bless_canonical(sftp, remote_base, sources, index_html, release="rollback")
    write_frontend_fingerprint(sftp, remote_base, f"{rel_root}/grooflow")
    switch_symlinks(client, sftp, remote_base, target)
    return 0


def main() -> int:
    parser = argparse.ArgumentParser(description="Deploy GrooFlow a Hostinger (SFTP)")
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--atomic", action="store_true", help="release versionada + symlink atómico")
    mode.add_argument("--rollback", nargs="?", const="", metavar="RELEASE", help="volver a la release anterior (o a RELEASE)")
    mode.add_argument("--list-releases", action="store_true")
    parser.add_argument("--backend-only", action="store_true", help="solo grooflow-backend (modo clásico)")
    parser.add_argument("--keep", type=int, default=KEEP_RELEASES_DEFAULT, help="releases a conservar (modo atómico)")
    parser.add_argument("--trust-host", action="store_true", help="registrar la huella SSH del servidor en known_hosts")
    args = parser.parse_args()

    env_file = resolve_env_file()
    if env_file is None:
        print(
            f"Faltan credenciales. Crea {USER_ENV_FILE} (chmod 600) a partir de deploy/ssh.env.example\n"
            "o indica la ruta con GROOFLOW_SSH_ENV.",
            file=sys.stderr,
        )
        return 1
    warn_insecure_permissions(env_file)
    env = load_env(env_file)

    needs_build = not (args.list_releases or args.rollback is not None or args.backend_only)
    if needs_build and not (FRONTEND_DIST / "index.html").exists():
        print(f"Falta build frontend: {FRONTEND_DIST}\n  cd ../GrooFlow && npm run build", file=sys.stderr)
        return 1

    remote_base = env["SSH_REMOTE_DIR"].rstrip("/")
    client = connect(env, args.trust_host)
    sftp = client.open_sftp()
    try:
        if args.list_releases:
            current = current_release(sftp, remote_base)
            for r in list_releases(sftp, remote_base):
                print(("* " if r == current else "  ") + r)
            if current is None:
                print("(modo clásico: grooflow-backend no es un symlink)")
            return 0
        if args.rollback is not None:
            code = rollback(client, sftp, remote_base, args.rollback or None)
        elif args.atomic:
            if args.backend_only:
                print("--backend-only no aplica en modo atómico (la release incluye ambos).", file=sys.stderr)
                return 1
            code = deploy_atomic(client, sftp, remote_base, args.keep)
        else:
            if current_release(sftp, remote_base) is not None:
                print("AVISO: el servidor usa releases atómicas; este deploy clásico escribirá sobre la release activa.", file=sys.stderr)
            code = deploy_classic(sftp, remote_base, args.backend_only)
    finally:
        sftp.close()
        client.close()

    if code == 0:
        print("Listo:")
        print("  App:  https://gestionveterinariagroomers.com/grooflow")
        print("  API:  https://gestionveterinariagroomers.com/grooflow/api/")
        print("  Comprueba: curl -I https://gestionveterinariagroomers.com/grooflow/.grooflow-canonical.json  (debe dar 403)")
    return code


if __name__ == "__main__":
    raise SystemExit(main())
