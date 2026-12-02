#!/usr/bin/env bash
# Sube SOLO este repo (grooflow-backend) a Hostinger.
# No toca el frontend GrooFlow ni el panel Gestión.
#
# Envoltorio de deploy-hostinger-sftp.py --backend-only, que además:
#   - lee credenciales fuera del repo (~/.config/grooflow/ssh.env o GROOFLOW_SSH_ENV),
#   - valida la huella SSH contra known_hosts (sin aceptar hosts nuevos en silencio),
#   - actualiza la huella canónica del guard para que no revierta el deploy.
#
# Uso:
#   ./deploy/deploy-hostinger.sh
#   ./deploy/deploy-hostinger.sh --trust-host     # solo la primera vez, tras verificar la huella
#
set -euo pipefail

DIR="$(cd "$(dirname "$0")" && pwd)"

for arg in "$@"; do
  case "$arg" in
    -h|--help)
      sed -n '2,14p' "$0"
      exit 0
      ;;
    --dry-run)
      echo "--dry-run ya no está soportado (el deploy por SFTP no tiene simulación)." >&2
      exit 1
      ;;
  esac
done

exec python3 "$DIR/deploy-hostinger-sftp.py" --backend-only "$@"
