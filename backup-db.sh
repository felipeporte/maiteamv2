#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT_DIR"

if [[ ! -f .env ]]; then
    echo "Falta .env en la raiz del proyecto." >&2
    exit 1
fi

# .env is trusted server configuration, matching deploy.sh.
set -a
source ./.env
set +a
AWS_DEFAULT_REGION="${AWS_DEFAULT_REGION:-us-east-1}"

: "${DB_HOST:?DB_HOST no definido en .env}"
: "${DB_NAME:?DB_NAME no definido en .env}"
: "${DB_USER:?DB_USER no definido en .env}"
: "${DB_PASS:?DB_PASS no definido en .env}"
: "${BACKUP_S3_URI:?BACKUP_S3_URI debe apuntar al bucket S3 de respaldos}"

if [[ "$BACKUP_S3_URI" != s3://* ]]; then
    echo "BACKUP_S3_URI debe tener el formato s3://bucket/ruta-opcional." >&2
    exit 1
fi

command -v mariadb-dump >/dev/null || command -v mysqldump >/dev/null || {
    echo "Instala mariadb-client o mysql-client para crear respaldos." >&2
    exit 1
}
command -v aws >/dev/null || {
    echo "Instala y configura AWS CLI para subir respaldos a S3." >&2
    exit 1
}

DUMP_BIN="$(command -v mariadb-dump || command -v mysqldump)"
TIMESTAMP="$(date -u +%Y-%m-%dT%H-%M-%SZ)"
BACKUP_NAME="${DB_NAME}-${TIMESTAMP}.sql.gz"
TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT

BACKUP_FILE="$TMP_DIR/$BACKUP_NAME"
CHECKSUM_FILE="$BACKUP_FILE.sha256"

MYSQL_PWD="$DB_PASS" "$DUMP_BIN" \
    --host="$DB_HOST" \
    --user="$DB_USER" \
    --single-transaction \
    --quick \
    --routines \
    --triggers \
    --events \
    --hex-blob \
    "$DB_NAME" | gzip -9 > "$BACKUP_FILE"

gzip -t "$BACKUP_FILE"
(cd "$TMP_DIR" && sha256sum "$BACKUP_NAME" > "$BACKUP_NAME.sha256")

S3_DESTINATION="${BACKUP_S3_URI%/}/$BACKUP_NAME"
AWS_ARGS=(--only-show-errors --sse AES256)
if [[ -n "${BACKUP_S3_KMS_KEY_ID:-}" ]]; then
    AWS_ARGS=(--only-show-errors --sse aws:kms --sse-kms-key-id "$BACKUP_S3_KMS_KEY_ID")
fi

CURRENT_SIZE="$(wc -c < "$BACKUP_FILE" | tr -d '[:space:]')"
MIN_PERCENT="${BACKUP_SIZE_MIN_PERCENT:-50}"
MAX_PERCENT="${BACKUP_SIZE_MAX_PERCENT:-200}"
if ! [[ "$MIN_PERCENT" =~ ^[0-9]+$ && "$MAX_PERCENT" =~ ^[0-9]+$ ]] || (( MIN_PERCENT < 1 || MAX_PERCENT < MIN_PERCENT )); then
    echo "BACKUP_SIZE_MIN_PERCENT y BACKUP_SIZE_MAX_PERCENT deben ser porcentajes enteros validos." >&2
    exit 1
fi

TRUSTED_PREFIX="${BACKUP_S3_URI%/}/trusted/"
QUARANTINE_PREFIX="${BACKUP_S3_URI%/}/quarantine/"
LAST_TRUSTED="$(aws --region "$AWS_DEFAULT_REGION" s3 ls "$TRUSTED_PREFIX" --recursive | awk '$4 ~ /\.sql\.gz$/ {print $3, $4}' | sort -k2,2 | tail -n 1)"
BASELINE_SIZE="${LAST_TRUSTED%% *}"
IS_ANOMALOUS=0
if [[ -n "$LAST_TRUSTED" ]] && (( CURRENT_SIZE * 100 < BASELINE_SIZE * MIN_PERCENT || CURRENT_SIZE * 100 > BASELINE_SIZE * MAX_PERCENT )); then
    IS_ANOMALOUS=1
fi

if (( IS_ANOMALOUS )); then
    S3_DESTINATION="$QUARANTINE_PREFIX$BACKUP_NAME"
    echo "ALERTA: tamano comprimido inusual: ${CURRENT_SIZE} bytes; respaldo anterior: ${BASELINE_SIZE} bytes. Se enviara a cuarentena." >&2
else
    S3_DESTINATION="$TRUSTED_PREFIX$BACKUP_NAME"
fi

aws --region "$AWS_DEFAULT_REGION" s3 cp "$BACKUP_FILE" "$S3_DESTINATION" "${AWS_ARGS[@]}"
aws --region "$AWS_DEFAULT_REGION" s3 cp "$CHECKSUM_FILE" "$S3_DESTINATION.sha256" "${AWS_ARGS[@]}"

if (( IS_ANOMALOUS )); then
    ALERT_MESSAGE="Respaldo de ${DB_NAME} enviado a cuarentena en ${S3_DESTINATION}. Tamano comprimido ${CURRENT_SIZE} bytes; ultimo respaldo aceptado ${BASELINE_SIZE} bytes; umbrales ${MIN_PERCENT}%-${MAX_PERCENT}%. Revisar la base de datos antes de aprobar este respaldo."
    if [[ -n "${BACKUP_ALERT_SNS_ARN:-}" ]]; then
        aws --region "$AWS_DEFAULT_REGION" sns publish --topic-arn "$BACKUP_ALERT_SNS_ARN" --subject "Alerta de respaldo de ${DB_NAME}" --message "$ALERT_MESSAGE"
    else
        logger -p user.err -t maiteam-backup "$ALERT_MESSAGE" || true
        echo "Configura BACKUP_ALERT_SNS_ARN para enviar esta alerta por correo o SMS." >&2
        exit 2
    fi
fi

echo "Respaldo enviado: $S3_DESTINATION"
echo "SHA-256: $(awk '{print $1}' "$CHECKSUM_FILE")"
