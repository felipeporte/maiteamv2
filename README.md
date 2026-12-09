# Club MaiTeam

Aplicacion PHP del sitio y panel interno del Club MaiTeam.

## Desarrollo local

Requisitos:

- Docker Desktop

Inicializa las variables locales y levanta los servicios:

```bash
cp .env.example .env
docker compose up -d --build
```

URLs locales:

- Sitio publico: http://localhost:8080/
- Panel interno: http://localhost:8080/interno/

MariaDB importa `maiteam.sql` solo al crear el volumen por primera vez.

Para detener los servicios:

```bash
docker compose down
```

Para eliminar tambien la base de datos local y volver a importar el SQL:

```bash
docker compose down -v
docker compose up -d --build
```

El ultimo comando elimina los datos guardados en la base local. No afecta la instancia de produccion.

## Produccion

En la instancia AWS el proyecto se mantiene con Git y la configuracion sensible vive en un archivo `.env` en la raiz del sitio.

Flujo de despliegue:

```bash
git pull --ff-only origin main
```

O, desde la raiz del proyecto:

```bash
./deploy.sh
```

Si cambian tablas o columnas:

```bash
mysql -u <usuario> -p <base> < interno/migration/003_asistencia_clases.sql
```

O bien:

```bash
./deploy.sh --migrate interno/migration/003_asistencia_clases.sql
```

Desde tu equipo local puedes usar el helper del repositorio:

```bash
./deploy-prod.sh
./deploy-prod.sh --migrate interno/migration/005_modalidades_competencia_asignacion.sql
./deploy-prod.sh --migrate interno/migration/006_deportistas_avatar.sql
./deploy-prod.sh --migrate interno/migration/007_eventos_federados.sql
./deploy-prod.sh --migrate interno/migration/008_eventos_federados_inscripcion_modalidad.sql
./deploy-prod.sh --migrate interno/migration/009_eventos_federados_unique_asignacion.sql
./deploy-prod.sh --migrate interno/migration/010_hojas_elementos_eventos_federados.sql
./deploy-prod.sh --migrate interno/migration/013_eventos_federados_tarifas_por_modalidad.sql
./deploy-prod.sh --migrate interno/migration/014_eventos_federados_cobros.sql
./deploy-prod.sh --migrate interno/migration/015_hojas_elementos_por_programa.sql
./deploy-prod.sh --migrate interno/migration/016_clases_extras.sql
./deploy-prod.sh --migrate interno/migration/017_excepciones_clases_particulares.sql
./deploy-prod.sh --migrate interno/migration/018_valor_particular_por_monitor.sql
```

Por defecto usa la llave local `~/Documents/maiteam/artistico.pem` y el host productivo configurado en el script. Puedes sobreescribirlos con `DEPLOY_HOST`, `DEPLOY_USER`, `DEPLOY_KEY` y `DEPLOY_REMOTE_DIR`.

El archivo `.env` no se versiona. Debe existir en cada servidor con las credenciales reales de la base de datos.

## Estructura

- `index.php`: sitio publico.
- `interno/`: panel PHP y modulos del club.
- `gala/`: ticketera de la gala vigente (Alicia en el Pais de las Maravillas) y su gestion en `gala/gestion/`.
- `gala/archivo/2025-enredados/`: gala 2025 de solo lectura (gastos y pagos).
- `certificados/`: generacion de certificados.
- `interno/migration/`: migraciones de base de datos.
- `compose.yaml`: servicios locales PHP y MariaDB.

Los respaldos, exportaciones SQL, credenciales, recibos y datos de produccion estan excluidos de Git.

## Respaldos de la base de datos en produccion

`backup-db.sh` crea un dump consistente de MariaDB, lo comprime, valida el archivo y lo sube cifrado a S3. El archivo temporal se elimina al terminar. No guarda copias en el mismo servidor, para que un incidente en la instancia no borre también el respaldo.

El script compara el tamaño comprimido con el último respaldo aceptado. Si cae por debajo del 50% o supera el 200% (umbrales configurables), lo guarda en `quarantine/` y no en `trusted/`, y genera una alerta. La primera copia se acepta como referencia. El tamaño es una señal para revisar, no una prueba de hackeo: cambios normales en los datos también pueden variar el tamaño. Configura Amazon SNS para recibir la alerta por correo/SMS; sin SNS, el aviso queda en el log y el comando termina con error para que cron lo detecte.

Configuracion inicial en AWS:

1. Crea un bucket S3 privado dedicado a respaldos y habilita versionado. Recomiendo retener al menos 30 dias de respaldos diarios; tres copias pueden no alcanzar si el incidente se detecta tarde. Configura S3 Lifecycle para expirar objetos antiguos despues de ese periodo. Para proteccion frente a borrados maliciosos, considera S3 Object Lock en modo Compliance al crear el bucket; esta opcion debe decidirse antes porque no se puede desactivar.
2. Asigna a la instancia EC2 un rol IAM con `s3:PutObject` para `maiteam/database/trusted/*` y `maiteam/database/quarantine/*`, `s3:ListBucket` limitado a `maiteam/database/trusted/` para consultar el tamano anterior, y `sns:Publish` solo al tema de alertas. Usa cifrado SSE-S3 o una llave KMS con permisos `kms:Encrypt` y `kms:GenerateDataKey`.
3. Instala `mariadb-client` y AWS CLI en la instancia, y agrega `BACKUP_S3_URI=s3://maiteam-db-backups-2026-11/maiteam/database` al `.env` de produccion. Configura `BACKUP_ALERT_SNS_ARN` y confirma una suscripcion de correo en el tema SNS. No guardes llaves AWS en el repositorio ni en `.env`; usa el rol IAM de EC2. Los umbrales se pueden ajustar con `BACKUP_SIZE_MIN_PERCENT` y `BACKUP_SIZE_MAX_PERCENT`.
4. Ejecuta `./backup-db.sh` manualmente una vez y confirma que aparecen el `.sql.gz` y su `.sha256` bajo `trusted/` en S3. Una variacion anormal se guarda bajo `quarantine/` para que no se confunda con un respaldo aceptado.
5. Programa la tarea con cron, por ejemplo a las 03:15 UTC cada dia: `15 3 * * * cd /var/www/html && ./backup-db.sh >> /var/log/maiteam-backup.log 2>&1`. Configura tambien una alerta si no llega un respaldo reciente.
6. Prueba periódicamente la recuperación en una base separada: descarga el archivo, verifica `sha256sum -c archivo.sql.gz.sha256`, descomprime y restaura con `mariadb`. Un respaldo que nunca se ha restaurado no demuestra que se pueda recuperar.

La retencion se administra desde S3 Lifecycle, no borrando objetos desde el script. Mantén acceso de lectura de respaldos separado del usuario de la aplicación y restringe quién puede cambiar políticas, versionado y retención del bucket.

## Gala 2026: Alicia en el Pais de las Maravillas

- `gala/`: pagina publica con venta de entradas por Mercado Pago (precio unico y cupo).
- `gala/entradas.php?t=...`: enlace privado del comprador con un QR por entrada.
- `gala/webhook.php`: notificaciones de Mercado Pago. Consulta el pago a la API y verifica moneda y monto antes de emitir entradas.
- `gala/gestion/`: PWA para el equipo con PIN de 6 digitos y roles: administracion (resumen, ordenes, cortesias, ajustes), puerta (validar QR o buscar por nombre) y casino (ventas en efectivo o tarjeta cobrada aparte con SumUp).

Puesta en marcha en produccion:

1. Configura `GALA_PIN_SECRET`, `GALA_ADMIN_PIN` y `GALA_PUBLIC_URL` en `.env` (ver `.env.example`). Usa el mismo `MERCADOPAGO_ACCESS_TOKEN` de particulares.
2. Aplica la migracion: `./deploy-prod.sh --migrate interno/migration/020_gala_alicia.sql`.
3. Mueve los datos de la gala 2025 en el servidor: `mkdir -p gala/archivo/2025-enredados && mv gala/data gala/receipts gala/archivo/2025-enredados/`.
4. Entra a `/gala/gestion/` con `GALA_ADMIN_PIN`. Eso crea el primer administrador. Despues define fecha, lugar, precio y cupo en Ajustes, crea los usuarios y productos, y abre la venta.

### Correo de entradas (Amazon SES)

Al confirmarse un pago, o al emitir una cortesia con correo, se envia al comprador el enlace a sus entradas con los codigos. Se envia una sola vez por orden; desde Gestion > Ordenes se puede reenviar. Si el correo falla, la compra no se ve afectada: queda marcada como "correo pendiente".

En local, los correos llegan a Mailpit: http://localhost:8025 (no salen a internet).

En produccion:

1. En la consola de AWS, abre SES en la misma region de la instancia y crea una identidad de dominio para `maiteam.cl` con Easy DKIM.
2. Agrega en el DNS de `maiteam.cl` los 3 registros CNAME de DKIM que entrega SES. Agrega tambien un registro TXT de DMARC, por ejemplo `_dmarc.maiteam.cl` con `v=DMARC1; p=none;`.
3. Pide salir del sandbox ("Request production access"). Mientras estes en el sandbox, SES solo envia a direcciones verificadas.
4. En SES > SMTP settings, crea credenciales SMTP. No son las llaves de AWS.
5. En el `.env` del servidor configura `SMTP_HOST=email-smtp.<region>.amazonaws.com`, `SMTP_PORT=587`, `SMTP_SECURE=tls`, `SMTP_USER`, `SMTP_PASS` y `MAIL_FROM=entradas@maiteam.cl`.
6. Emite una cortesia con tu correo para probar.

La camara para leer QR necesita HTTPS. En el celular, instala la gestion con "Agregar a pantalla de inicio".
