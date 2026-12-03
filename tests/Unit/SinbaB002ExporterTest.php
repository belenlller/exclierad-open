<?php

namespace Tests\Unit;

use App\Domain\Compliance\Sinba\SinbaB002Exporter;
use App\Domain\Compliance\Sinba\SinbaB002Layout;
use App\Domain\Compliance\Sinba\SinbaSeulInvalidWords;
use App\Models\Patient;
use App\Models\Study;
use App\Models\StudyDiagnosis;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Motor del exportador SINBA GIIS-B002-05-09 (M-005, primer corte de código).
 *
 * Blinda la capa de FORMATO — independiente de las 3 decisiones de esquema pendientes del responsable del producto.
 * Sin BD: usa modelos en memoria (relaciones seteadas con setRelation) para probar el mapeo y los
 * transforms puros. El contrato clave: siempre 82 campos, columnas FALTA vacías (sin dato inventado).
 */
class SinbaB002ExporterTest extends TestCase
{
    private SinbaB002Exporter $exporter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exporter = new SinbaB002Exporter;
    }

    public function test_el_layout_tiene_exactamente_82_columnas(): void
    {
        $this->assertSame(82, SinbaB002Layout::count());
        $this->assertCount(82, SinbaB002Layout::names());
        // El header emitido también trae 82 campos pipe-delimited.
        $this->assertCount(82, explode('|', $this->exporter->header()));
    }

    public function test_serialize_row_siempre_emite_82_campos_incluso_vacio(): void
    {
        $line = $this->exporter->serializeRow([]);
        $this->assertCount(82, explode('|', $line));
        // Fila vacía: 81 pipes, ningún dato.
        $this->assertSame(81, substr_count($line, '|'));
    }

    public function test_serialize_row_rechaza_columna_desconocida(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->exporter->serializeRow(['NO_EXISTE' => 'x']);
    }

    public function test_serialize_row_respeta_el_orden_del_layout(): void
    {
        $line = $this->exporter->serializeRow([
            'NOMBRE' => 'JUAN',
            'CEDULARESPONSABLE' => '12345',
        ]);
        $fields = explode('|', $line);
        // NOMBRE es la columna 4 (índice 3); CEDULARESPONSABLE la 82 (índice 81).
        $this->assertSame('JUAN', $fields[3]);
        $this->assertSame('12345', $fields[81]);
        $this->assertSame('', $fields[0]); // CLUES (FALTA) vacío
    }

    public function test_sanitize_name_vacia_placeholders_anonimos(): void
    {
        $this->assertSame('', $this->exporter->sanitizeName('DESCONOCIDO'));
        $this->assertSame('', $this->exporter->sanitizeName('  sin nombre '));
        $this->assertSame('', $this->exporter->sanitizeName('XXX'));
        // Un nombre real se conserva tal cual.
        $this->assertSame('María', $this->exporter->sanitizeName('María'));
    }

    public function test_sanitize_especifique_aplica_catalogo_oficial_seul(): void
    {
        // Un valor que repite una opción ya catalogada se invalida (se emite vacío).
        $this->assertSame('', $this->exporter->sanitizeEspecifique('ESPECIFIQUEPROCEDENCIA', 'CONSULTA EXTERNA'));
        // Sin acentos ni mayúsculas: SEUL compara normalizado.
        $this->assertSame('', $this->exporter->sanitizeEspecifique('ESPECIFIQUEPROCEDENCIA', 'consulta  externa'));
        $this->assertSame('', $this->exporter->sanitizeEspecifique('OTROMETODO', 'Hormonal Oral'));
        // Un valor genuinamente "otro" (no catalogado) se conserva.
        $this->assertSame('Traslado externo privado', $this->exporter->sanitizeEspecifique('ESPECIFIQUEPROCEDENCIA', 'Traslado externo privado'));
        // Una columna que NO es de especifique no filtra por catálogo.
        $this->assertSame('CONSULTA EXTERNA', $this->exporter->sanitizeEspecifique('NOMBRE', 'CONSULTA EXTERNA'));
    }

    public function test_catalogo_seul_solo_cubre_campos_especifique_de_b002(): void
    {
        // Contrato: solo las 2 columnas de especifique de B002 mapean a un campo del catálogo.
        $this->assertSame('especifiqueProcedencia', SinbaSeulInvalidWords::fieldForColumn('ESPECIFIQUEPROCEDENCIA'));
        $this->assertSame('otroMetodo', SinbaSeulInvalidWords::fieldForColumn('OTROMETODO'));
        $this->assertNull(SinbaSeulInvalidWords::fieldForColumn('CURPPACIENTE'));
        // El catálogo transcrito trae exactamente los 2 grupos de la sección Egresos del PDF.
        $this->assertSame(['especifiqueProcedencia', 'otroMetodo'], array_keys(SinbaSeulInvalidWords::BY_FIELD));
        // Un campo desconocido nunca invalida.
        $this->assertFalse(SinbaSeulInvalidWords::isInvalid('campoInexistente', 'CONSULTA'));
    }

    public function test_formato_de_fecha_dd_mm_aaaa(): void
    {
        $this->assertSame('05/03/1990', $this->exporter->formatDate('1990-03-05'));
        $this->assertSame('', $this->exporter->formatDate(null));
        $this->assertSame('', $this->exporter->formatDate(''));
    }

    public function test_derivaciones_desde_curp(): void
    {
        // CURP de ejemplo: posición 11 = 'M' (mujer), posiciones 12-13 = 'DF'.
        $curp = 'GOMC900305MDFRNL08';
        $this->assertSame('2', $this->exporter->curpSex($curp)); // M -> 2 (mujer)
        $this->assertSame('DF', $this->exporter->curpStateLetters($curp));
        // Hombre: posición 11 = 'H' -> 1.
        $this->assertSame('1', $this->exporter->curpSex('GOMC900305HDFRNL08'));
    }

    public function test_map_study_llena_solo_columnas_existe_y_deja_falta_vacio(): void
    {
        $patient = new Patient([
            'first_name' => 'ANA',
            'paternal_last_name' => 'PEREZ',
            'maternal_last_name' => 'LOPEZ',
            'birth_date' => '1985-07-20',
            'curp' => 'PELA850720MDFRPN04',
        ]);

        $radiologist = new User(['professional_id' => 'CED-99887']);

        $primary = new StudyDiagnosis(['cie_title' => 'Neumonia', 'is_primary' => true]);
        $secondary = new StudyDiagnosis(['cie_title' => 'Otra', 'is_primary' => false]);

        $study = new Study;
        $study->setRelation('patient', $patient);
        $study->setRelation('radiologist', $radiologist);
        $study->setRelation('diagnoses', new Collection([$secondary, $primary]));

        $values = $this->exporter->mapStudy($study);

        // Columnas EXISTE llenas con dato real.
        $this->assertSame('ANA', $values['NOMBRE']);
        $this->assertSame('PEREZ', $values['PRIMERAPELLIDO']);
        $this->assertSame('LOPEZ', $values['SEGUNDOAPELLIDO']);
        $this->assertSame('20/07/1985', $values['FECHANACIMIENTO']);
        $this->assertSame('PELA850720MDFRPN04', $values['CURPPACIENTE']);
        $this->assertSame('Neumonia', $values['DESCRIPCIONAFECCIONPRINCIPAL']);
        $this->assertSame('CED-99887', $values['CEDULARESPONSABLE']);
        // Derivadas de CURP.
        $this->assertSame('2', $values['SEXOCURP']);
        $this->assertSame('DF', $values['ENTIDADNACIMIENTO']);

        // Una columna FALTA nunca se rellena.
        $this->assertArrayNotHasKey('CLUES', $values);

        // La fila serializada mantiene el contrato de 82 campos.
        $this->assertCount(82, explode('|', $this->exporter->serializeRow($values)));
    }

    /**
     * Corte auditoría PARCIAL (2026-07-23): las 15 columnas marcadas PARCIAL en el layout se auditaron
     * contra el diccionario y TODAS siguen sin ser exportables (exigen CATALOG_KEY / estructura / episodio
     * que el sistema aún no captura). Este test blinda esa clasificación honesta: `mapStudy` no llena ninguna
     * PARCIAL y la fila serializada las emite VACÍAS. Si alguien intenta cablear una PARCIAL con dato de
     * texto libre sin pasar por catálogo, este test truena y obliga a documentar la reclasificación.
     */
    public function test_columnas_parcial_se_emiten_vacias_hasta_tener_catalogo(): void
    {
        $patient = new Patient([
            'first_name' => 'ANA',
            'paternal_last_name' => 'PEREZ',
            'maternal_last_name' => 'LOPEZ',
            'birth_date' => '1985-07-20',
            'curp' => 'PELA850720MDFRPN04',
            // Datos que en el sistema existen como texto libre pero NO son catálogo B002:
            'gender' => 'Otro',
            'civil_status' => 'Casada',
            'state' => 'CHIHUAHUA',
            'municipality' => 'JUAREZ',
        ]);

        $study = new Study;
        $study->setRelation('patient', $patient);
        $study->setRelation('radiologist', new User(['professional_id' => 'CED-1', 'name' => 'DR JUAN PEREZ']));
        $study->setRelation('diagnoses', new Collection);

        $values = $this->exporter->mapStudy($study);
        $coverage = SinbaB002Layout::coverage();
        $fields = explode('|', $this->exporter->serializeRow($values));
        $names = SinbaB002Layout::names();

        $parcial = array_keys(array_filter($coverage, static fn ($s) => $s === SinbaB002Layout::PARCIAL));
        // El layout debe seguir teniendo exactamente 15 PARCIAL (contrato de cobertura del corte).
        $this->assertCount(15, $parcial);

        foreach ($parcial as $name) {
            // mapStudy nunca llena una PARCIAL con dato de texto libre.
            $this->assertArrayNotHasKey($name, $values, "PARCIAL {$name} no debe llenarse en mapStudy");
            // Y la posición correspondiente en la fila serializada sale vacía.
            $pos = array_search($name, $names, true);
            $this->assertSame('', $fields[$pos], "PARCIAL {$name} debe emitirse vacía");
        }
    }

    public function test_map_study_sin_paciente_no_revienta(): void
    {
        $study = new Study;
        $study->setRelation('patient', null);
        $study->setRelation('radiologist', null);
        $study->setRelation('diagnoses', new Collection);

        $values = $this->exporter->mapStudy($study);
        $this->assertSame(82, count(explode('|', $this->exporter->serializeRow($values))));
    }

    public function test_columnas_no_aplica_se_emiten_con_su_valor_del_diccionario(): void
    {
        // Regla del 100% de variables: las N-A NO van vacías, van con su sentinela no-aplica.
        // Cada valor es la regla "en caso contrario, se debe registrar el valor X" del DICCIONARIO
        // OFICIAL (GIIS-B002-05-09.pdf), no una inferencia de la muestra; los IDs citados son los del
        // PDF. En el alcance del sistema el antecedente nunca se cumple → siempre aplica ese "en caso
        // contrario". La muestra DFSSA (EGR-DFSSA-2605.txt:3-5) coincide y corrobora.
        $na = $this->exporter->naDefaults();

        // Terapia intensiva/intermedia (IDs 38-41): "en caso contrario, 0" — el sistema sin esos servicios.
        $this->assertSame('0', $na['TERAPIAINTENSIVADIAS']);
        $this->assertSame('0', $na['TERAPIAINTENSIVAHORAS']);
        $this->assertSame('0', $na['TERAPIAINTERMEDIADIAS']);
        $this->assertSame('0', $na['TERAPIAINTERMEDIAHORAS']);
        // Bloque obstétrico: aplica solo con código CIE de embarazo/parto; "en caso contrario" el
        // diccionario fija el sentinela por variable (ID entre paréntesis).
        $this->assertSame('-1', $na['EXTRACCIONEXPULSION']);       // ID 73: "en caso contrario, -1"
        $this->assertSame('88', $na['EDADGESTACIONAL']);           // ID 74: "en caso contrario, 88 (NO APLICA)"
        $this->assertSame('-1', $na['TIPOATENCIONOBSTETRICA']);    // ID 75: "en caso contrario, -1"
        $this->assertSame('-1', $na['TIPOPARTO']);                 // ID 76: "en caso contrario, -1"
        $this->assertSame('-1', $na['TIPOPROCABORTO']);            // ID 77: "en caso contrario, -1"
        $this->assertSame('-1', $na['PRODUCTOEMBARAZO']);          // ID 78: "en caso contrario, -1"
        $this->assertSame('0', $na['TOTALPRODUCTOS']);             // ID 79: "en caso contrario, 0"
        $this->assertSame('-1', $na['PLANIFICACIONFAMILIAR']);     // ID 80: "en caso contrario, -1"
        // Campos de texto libre: su no-aplica es vacío (regla explícita del diccionario).
        $this->assertSame('', $na['OTROMETODO']);                  // ID 81: "en caso contrario, se debe dejar vacío"
        $this->assertSame('', $na['PRODUCTOS']);                   // Sección producto: "no aplica → campo vacío (||)"
    }

    public function test_na_defaults_coincide_exactamente_con_las_columnas_no_aplica_del_layout(): void
    {
        // Contrato: toda columna N-A del layout tiene default, y ningún default apunta a otra cosa.
        $naLayout = array_keys(array_filter(
            SinbaB002Layout::coverage(),
            static fn (string $status) => $status === SinbaB002Layout::NO_APLICA
        ));
        sort($naLayout);

        $naDefaults = array_keys($this->exporter->naDefaults());
        sort($naDefaults);

        $this->assertSame($naLayout, $naDefaults);
        $this->assertCount(14, $naDefaults); // 4 terapia + 10 obstétricas
    }

    public function test_dato_real_sobreescribe_el_sentinela_no_aplica(): void
    {
        // Si algún día se captura un valor real de una columna N-A (p. ej. OTB en var 72), el mapeo
        // manda: el default no debe pisar el dato. Aquí lo probamos por serialización directa.
        $line = $this->exporter->serializeRow(array_merge(
            $this->exporter->naDefaults(),
            ['PLANIFICACIONFAMILIAR' => '3']
        ));
        $fields = explode('|', $line);
        // PLANIFICACIONFAMILIAR es la columna 72 (índice 71).
        $this->assertSame('3', $fields[71]);
        // Y una N-A no sobreescrita conserva su sentinela (TERAPIAINTENSIVADIAS = col 38, índice 37).
        $this->assertSame('0', $fields[37]);
    }

    public function test_map_study_emite_los_sentinelas_no_aplica_en_toda_fila(): void
    {
        // Incluso una fila sin paciente ni diagnóstico debe traer los N-A poblados (100% de variables).
        $study = new Study;
        $study->setRelation('patient', null);
        $study->setRelation('radiologist', null);
        $study->setRelation('diagnoses', new Collection);

        $values = $this->exporter->mapStudy($study);
        $this->assertSame('0', $values['TERAPIAINTENSIVADIAS']);
        $this->assertSame('88', $values['EDADGESTACIONAL']);
        $this->assertSame('-1', $values['PLANIFICACIONFAMILIAR']);
    }

    public function test_numero_servicios_adicional_se_deriva_a_cero(): void
    {
        // Derivación honesta con respaldo del diccionario (var 35: valores 0/1/2, "en caso contrario 0").
        // el sistema no tiene módulo de servicios adicionales (var 36 en estado FALTA) → conteo = 0.
        $this->assertSame('0', $this->exporter->derivedDefaults()['NUMEROSERVICIOSADICIONAL']);

        // Se emite en toda fila, incluso sin paciente, y es DERIVABLE en el layout (no N-A ni FALTA).
        $study = new Study;
        $study->setRelation('patient', null);
        $study->setRelation('radiologist', null);
        $study->setRelation('diagnoses', new Collection);
        $values = $this->exporter->mapStudy($study);
        $this->assertSame('0', $values['NUMEROSERVICIOSADICIONAL']);
        $this->assertSame(
            SinbaB002Layout::DERIVABLE,
            SinbaB002Layout::coverage()['NUMEROSERVICIOSADICIONAL']
        );
    }

    public function test_mujer_fertil_no_se_fabrica(): void
    {
        // Honestidad de cumplimiento: MUJERFERTIL es clínica (embarazo/puerperio), NO derivable de
        // sexo+edad. Se reclasificó a FALTA y el exportador NUNCA la rellena (ni N-A ni derivado).
        $this->assertSame(SinbaB002Layout::FALTA, SinbaB002Layout::coverage()['MUJERFERTIL']);
        $this->assertArrayNotHasKey('MUJERFERTIL', $this->exporter->naDefaults());
        $this->assertArrayNotHasKey('MUJERFERTIL', $this->exporter->derivedDefaults());

        // Incluso con una paciente mujer en edad fértil (CURP posición 11 = 'M'), sale vacía.
        $patient = new Patient([
            'first_name' => 'ANA',
            'birth_date' => '1990-05-10',
            'curp' => 'PELA900510MDFRPN04',
        ]);
        $study = new Study;
        $study->setRelation('patient', $patient);
        $study->setRelation('radiologist', null);
        $study->setRelation('diagnoses', new Collection);
        $values = $this->exporter->mapStudy($study);

        $this->assertSame('2', $values['SEXOCURP']); // sí la reconoce como mujer...
        $this->assertArrayNotHasKey('MUJERFERTIL', $values); // ...pero NO afirma su estado obstétrico.
    }

    public function test_paisorigen_se_deriva_del_pais_de_la_curp_del_paciente(): void
    {
        // Var 8 PAISORIGEN = país de nacimiento del PACIENTE (dict ID 8). Derivable de la CURP:
        // estado mexicano en pos. 12-13 → 142 (MÉXICO); NE / inválida / ausente → 248 (NO ESPECIFICADO,
        // fallback explícito del diccionario). Reclasificada FALTA → DERIVABLE.
        $this->assertSame(SinbaB002Layout::DERIVABLE, SinbaB002Layout::coverage()['PAISORIGEN']);

        // Transform puro: solo un estado mexicano confirma México.
        $this->assertSame('142', $this->exporter->curpCountry('PELA850720MDFRPN04')); // DF -> México
        $this->assertSame('142', $this->exporter->curpCountry('XXXX000101HNTXXX00')); // NT (Nayarit)
        $this->assertSame('248', $this->exporter->curpCountry('XEXX010101HNEXXXA4')); // NE -> extranjero
        $this->assertSame('248', $this->exporter->curpCountry('XXXX000101H99XXX00')); // código no-estado

        // Base default: toda fila trae PAISORIGEN, y sin CURP es el 248 honesto (no un valor vacío).
        $this->assertSame('248', $this->exporter->derivedDefaults()['PAISORIGEN']);

        // Paciente con CURP mexicana → 142.
        $mx = new Study;
        $mx->setRelation('patient', new Patient(['curp' => 'PELA850720MDFRPN04']));
        $mx->setRelation('radiologist', null);
        $mx->setRelation('diagnoses', new Collection);
        $this->assertSame('142', $this->exporter->mapStudy($mx)['PAISORIGEN']);

        // Paciente extranjero (CURP NE) → 248, sin afirmar un país concreto.
        $ne = new Study;
        $ne->setRelation('patient', new Patient(['curp' => 'XEXX010101HNEXXXA4']));
        $ne->setRelation('radiologist', null);
        $ne->setRelation('diagnoses', new Collection);
        $this->assertSame('248', $this->exporter->mapStudy($ne)['PAISORIGEN']);

        // Sin paciente → conserva el default 248 (variable obligatoria, 100% de columnas).
        $sinPac = new Study;
        $sinPac->setRelation('patient', null);
        $sinPac->setRelation('radiologist', null);
        $sinPac->setRelation('diagnoses', new Collection);
        $this->assertSame('248', $this->exporter->mapStudy($sinPac)['PAISORIGEN']);

        // PAISNACIMIENTO (var 77, del PRESTADOR) NO se confunde con PAISORIGEN: sigue FALTA y vacía.
        $this->assertSame(SinbaB002Layout::FALTA, SinbaB002Layout::coverage()['PAISNACIMIENTO']);
        $this->assertArrayNotHasKey('PAISNACIMIENTO', $this->exporter->mapStudy($mx));
    }

    public function test_derived_defaults_no_pisan_las_no_aplica(): void
    {
        // Contrato: N-A y derivados fijos son conjuntos de columnas disjuntos (no compiten por la misma).
        $overlap = array_intersect_key($this->exporter->naDefaults(), $this->exporter->derivedDefaults());
        $this->assertSame([], $overlap);
    }
}
