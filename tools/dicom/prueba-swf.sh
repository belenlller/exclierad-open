#!/bin/zsh
# Ensayo de punta a punta del flujo IHE SWF con DCMTK real, sin modalidad ni base de producción:
#   admisión → archivo de worklist → wlmscpfs → findscu -W (C-FIND) → echoscu → MPPS N-CREATE y N-SET
#   (mppsscu, compilado sobre DCMTK) → rad:mpps-scp mueve el estado → la worklist se vacía.
# Usa una base SQLite temporal y puertos altos. Datos ficticios. Uso: tools/dicom/prueba-swf.sh
set -euo pipefail

APP="$(cd "$(dirname "$0")/../.." && pwd)"
BIN="${DCMTK_BIN:-/opt/homebrew/bin}"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/prueba-swf.XXXXXX")"
MWL_PORT="${MWL_PORT:-31112}"
MPPS_PORT="${MPPS_PORT:-31113}"
PIDS=()
trap 'for p in $PIDS; do kill $p 2>/dev/null || true; done; rm -rf "$WORK"' EXIT

paso() { print -- "\n== $1"; }
# Espera a que el servicio escuche (artisan tarda varios segundos en arrancar; con 1 s fijo la consulta llegaba antes).
esperar_puerto() { for _ in {1..30}; do lsof -nP -iTCP:"$1" -sTCP:LISTEN >/dev/null 2>&1 && return 0; sleep 0.5; done; print "FALLA: nadie escucha en $1"; exit 1; }

paso "Compilar mppsscu (cliente MPPS sobre DCMTK)"
clang++ -std=c++17 -O1 -I"${BIN%/bin}/include" -L"${BIN%/bin}/lib" "$APP/tools/dicom/mppsscu.cc" \
  -ldcmnet -ldcmdata -loflog -lofstd -o "$WORK/mppsscu"

export DB_CONNECTION=sqlite DB_DATABASE="$WORK/e2e.sqlite" CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
export DICOM_MWL_ENABLED=true DICOM_MWL_DIR="$WORK/mwl" DICOM_MWL_AET=RIS_MWL DICOM_MPPS_AET=RIS_MPPS DCMTK_BIN="$BIN"
touch "$DB_DATABASE"
cd "$APP"
php artisan migrate --force -q

paso "Admisión de un paciente ficticio (estudio EN_PROCESO con una RM en la sala RM_SALA1)"
php artisan tinker --execute='
use App\Models\{Branch,Modality,StudyType,Equipment,Patient,Payer,Study};
$b = Branch::create(["name" => "Unidad de ensayo"]);
$m = Modality::firstOrCreate(["code" => "RM"], ["name" => "Resonancia"]);
$t = StudyType::create(["modality_id" => $m->id, "name" => "RM de rodilla", "active" => true]);
Equipment::create(["branch_id" => $b->id, "modality_id" => $m->id, "name" => "Resonador 1", "code" => "R1", "ae_title" => "RM_SALA1", "ip_address" => "127.0.0.1", "station_name" => "RMSALA1", "mwl_enabled" => true, "capacity" => 1, "sort_order" => 10, "active" => true]);
$p = Patient::create(["first_name" => "Paciente", "paternal_last_name" => "Ensayo", "maternal_last_name" => "Núñez", "gender" => "F", "birth_date" => "1990-01-02", "municipality" => "NO ESPECIFICADO", "phone_primary" => "5500000000"]);
$pay = Payer::firstOrCreate(["name" => "Convenio de ensayo"]);
DB::transaction(function () use ($p, $b, $pay, $t) {
  $s = Study::create(["patient_id" => $p->id, "branch_id" => $b->id, "payer_id" => $pay->id, "study_date" => now(), "status" => App\Enums\StudyStatus::EN_PROCESO]);
  $s->studyTypes()->attach($t->id);
});
echo "estudio=".Study::max("id")."\n";'
ls "$WORK/mwl/RIS_MWL"

paso "wlmscpfs (rad:mwl-scp) y consulta de la modalidad RM_SALA1 con findscu -W"
php artisan rad:mwl-scp --port="$MWL_PORT" > "$WORK/mwl.log" 2>&1 &
PIDS+=($!)
esperar_puerto "$MWL_PORT"
cat > "$WORK/q.dump" <<'EOF'
(0008,0050) SH []
(0010,0010) PN []
(0010,0020) LO []
(0020,000d) UI []
(0040,0100) SQ
(fffe,e000) -
(0008,0060) CS []
(0040,0001) AE [RM_SALA1]
(0040,0002) DA []
(0040,0009) SH []
(0040,0010) SH []
(fffe,e00d) -
(fffe,e0dd) -
EOF
"$BIN/dump2dcm" -q "$WORK/q.dump" "$WORK/q.dcm"
"$BIN/findscu" -W -v -aet RM_SALA1 -aec RIS_MWL 127.0.0.1 "$MWL_PORT" "$WORK/q.dcm" 2>&1 | tee "$WORK/find1.txt" | grep -E "Find Response|\(0008,0050\)|\(0010,0020\)|\(0020,000d\)|\(0040,0009\)|\(0040,0010\)"
# Valor de una etiqueta en la primera respuesta pendiente (no en la consulta que findscu repite). Un UID de
# longitud impar viene relleno con NUL: se quitan, o grep toma la salida por binaria y el valor sale vacío.
valor() { LC_ALL=C tr -d '\000' < "$WORK/find1.txt" | sed -n '/Find Response: 1 (Pending)/,$p' | grep -m1 "$1" | sed -E 's/.*\[([^] ]*) ?\].*/\1/'; }
ACC=$(valor '(0008,0050)')
SUID=$(valor '(0020,000d)')
SPS=$(valor '(0040,0009)')
print "AccessionNumber=$ACC SPS=$SPS"
[[ -n "$ACC" && -n "$SPS" ]] || { print "FALLA: la worklist no devolvió el procedimiento"; exit 1; }

paso "Receptor MPPS (rad:mpps-scp) y C-ECHO con echoscu"
php artisan rad:mpps-scp --port="$MPPS_PORT" > "$WORK/mpps.log" 2>&1 &
PIDS+=($!)
esperar_puerto "$MPPS_PORT"
"$BIN/echoscu" -v -aet RM_SALA1 -aec RIS_MPPS 127.0.0.1 "$MPPS_PORT" 2>&1 | grep -E "Received Echo Response|Association Accepted"

paso "Un AE que no es de un equipo no abre asociación (revisión de seguridad 2.0, I4)"
INTRUSO=$("$BIN/echoscu" -aet INTRUSO -aec RIS_MPPS 127.0.0.1 "$MPPS_PORT" 2>&1 || true)
if [[ "$INTRUSO" == *"Calling AE Title Not Recognized"* ]]; then
  print "INTRUSO: asociación rechazada (Calling AE Title Not Recognized)"
else
  print "FALLA: el AE INTRUSO abrió asociación"; exit 1
fi

PPS_UID="2.25.$(date +%s)$RANDOM"
cat > "$WORK/create.dump" <<EOF
(0008,0005) CS [ISO_IR 100]
(0008,0060) CS [MR]
(0010,0020) LO []
(0040,0241) AE [RM_SALA1]
(0040,0244) DA [$(date +%Y%m%d)]
(0040,0245) TM [$(date +%H%M%S)]
(0040,0252) CS [IN PROGRESS]
(0040,0254) LO [RM de rodilla]
(0040,0270) SQ
(fffe,e000) -
(0008,0050) SH [$ACC]
(0020,000d) UI [$SUID]
(0040,0009) SH [$SPS]
(fffe,e00d) -
(fffe,e0dd) -
(0040,0340) SQ
(fffe,e0dd) -
EOF
cat > "$WORK/set.dump" <<EOF
(0040,0250) DA [$(date +%Y%m%d)]
(0040,0251) TM [$(date +%H%M%S)]
(0040,0252) CS [COMPLETED]
(0040,0340) SQ
(fffe,e000) -
(0020,000e) UI [2.25.71]
(0008,1140) SQ
(fffe,e000) -
(0008,1150) UI [1.2.840.10008.5.1.4.1.1.4]
(0008,1155) UI [2.25.711]
(fffe,e00d) -
(fffe,e000) -
(0008,1150) UI [1.2.840.10008.5.1.4.1.1.4]
(0008,1155) UI [2.25.712]
(fffe,e00d) -
(fffe,e0dd) -
(fffe,e00d) -
(fffe,e0dd) -
EOF
"$BIN/dump2dcm" -q "$WORK/create.dump" "$WORK/create.dcm"
"$BIN/dump2dcm" -q "$WORK/set.dump" "$WORK/set.dcm"

paso "MPPS N-CREATE IN PROGRESS (Explicit VR Little Endian)"
"$WORK/mppsscu" 127.0.0.1 "$MPPS_PORT" RIS_MPPS RM_SALA1 create "$PPS_UID" "$WORK/create.dcm"

paso "MPPS N-SET COMPLETED (Implicit VR Little Endian)"
"$WORK/mppsscu" 127.0.0.1 "$MPPS_PORT" RIS_MPPS RM_SALA1 set "$PPS_UID" "$WORK/set.dcm" implicit

paso "N-SET otra vez sobre el paso ya terminado (debe rechazarse con 0x0110)"
"$WORK/mppsscu" 127.0.0.1 "$MPPS_PORT" RIS_MPPS RM_SALA1 set "$PPS_UID" "$WORK/set.dcm" || true

paso "Estado en la base y bitácora"
php artisan tinker --execute='
$s = App\Models\Study::first(); $e = App\Models\DicomWorklistEntry::first(); $p = App\Models\DicomMppsStep::first();
echo "estudio.status=".$s->status->name." worklist=".$e->status." mpps=".$p->status." series=".$p->series_count." imagenes=".$p->instances_count."\n";
echo "admitido=".($s->admitted_at ? "si" : "no")." inicio=".($s->exam_started_at ? "si" : "no")." fin=".($s->exam_completed_at ? "si" : "no")."\n";
echo "bitacora=".App\Models\AuditLog::where(fn ($q) => $q->where("action","like","M%")->orWhere("action","like","STUDY_%"))->orderBy("id")->pluck("action")->implode(",")."\n";'

paso "La modalidad vuelve a consultar: ya no hay procedimiento pendiente"
N=$("$BIN/findscu" -W -v -aet RM_SALA1 -aec RIS_MWL 127.0.0.1 "$MWL_PORT" "$WORK/q.dcm" 2>&1 | LC_ALL=C tr -d '\000' | grep -cE "Find Response: [0-9]+ \(Pending\)" || true)
print "respuestas pendientes: $N"
[[ "$N" == "0" ]] || { print "FALLA: el procedimiento adquirido sigue en la worklist"; exit 1; }

paso "Log del receptor MPPS"
cat "$WORK/mpps.log"
print "\nOK"
