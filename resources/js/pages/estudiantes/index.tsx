import { TarjetasEsqueleto } from '@/components/esqueleto';
import { botonBarra, nombreBarra } from '@/components/estudiantes/barra';
import { Cabecera } from '@/components/estudiantes/cabecera';
import { BotonConstancias } from '@/components/estudiantes/constancias';
import { BotonCupos, puedeEditarCupos } from '@/components/estudiantes/cupos';
import { sedeInfo } from '@/components/estudiantes/etiquetas';
import { FichaEstudiante } from '@/components/estudiantes/ficha-estudiante';
import { ListaEstudiantes } from '@/components/estudiantes/lista-estudiantes';
import { BotonDeshacer, BotonPromover, puedePromover } from '@/components/estudiantes/promocion';
import { BarraSeleccion } from '@/components/estudiantes/seleccion';
import { TableroGrupos } from '@/components/estudiantes/tablero-grupos';
import { VeloFicha } from '@/components/ficha';
import { ExportarExcel, urlLibro } from '@/components/informe/exportar-excel';
import { useListaConFicha } from '@/hooks/use-lista-con-ficha';
import { useNavegando } from '@/hooks/use-navegando';
import PanelLayout from '@/layouts/panel-layout';
import {
    type Estudiante,
    type FichaDetalle,
    type FiltroEstado,
    type Grado,
    type GradoPorAsignar,
    type Grupo,
    type GrupoDestino,
    type Resultado,
    type Sabatina,
    type SedeFiltro,
    cumpleEstado,
    cumpleTexto,
    gradoSabatina,
    palabras,
} from '@/lib/estudiantes';
import { puede } from '@/lib/permisos';
import { type SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/react';
import { FileSpreadsheet, FileText, GraduationCap, NotebookPen } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';

type Props = {
    anios: { id: number; anio: number; estado: string }[];
    anio: number;
    sedes: SedeFiltro[];
    sede: string | null;
    todasLasSedes: boolean;
    /** Las sedes cuyo libro de matrícula en Excel puede bajar. */
    libroSedes: string[];
    grados: Grado[];
    gradoId: number | null;
    sabatina: Sabatina;
    totales: { activos: number; nuevos: number; antiguos: number; retirados: number };
    /** En qué año y grado hay estudiantes sin grupo o sin técnica. */
    porAsignar: GradoPorAsignar[];
    /** ?por_asignar=1: la lista empieza filtrada con ellos. */
    soloPorAsignar: boolean;
    grupos: Grupo[];
    gruposDestino: GrupoDestino[];
    estudiantes: Estudiante[];
    /** Las técnicas que se ofrecen (para asignarla a varios de 10.º u 11.º). */
    modalidades: { id: number; nombre: string }[];
    busqueda?: Resultado[];
    detalle: FichaDetalle | null;
};

/**
 * Tablero del grado: grados arriba, los grupos en tarjetas y la lista con la
 * ficha del estudiante elegido. Cambiar de grado o de año es una visita nueva
 * (router.get), así que todo este estado vuelve a empezar solo. Mientras llega,
 * el grado pulsado ya se ve elegido y, si tarda, tarjetas y filas en esqueleto.
 */
export default function Estudiantes({
    anios,
    anio,
    sedes,
    sede,
    todasLasSedes,
    libroSedes,
    grados,
    gradoId,
    sabatina,
    totales,
    porAsignar,
    soloPorAsignar,
    grupos: gruposServidor,
    gruposDestino,
    estudiantes,
    modalidades,
    busqueda,
    detalle,
}: Props) {
    // Si la URL trae ?ver= (p. ej. desde la búsqueda global), se abre con esa ficha.
    const inicial = detalle ? estudiantes.find((e) => e.id === detalle.estudiante.id) : undefined;
    const [grupoId, setGrupoId] = useState<number | null>(null);
    const [estado, setEstado] = useState<FiltroEstado>(() => {
        const pedido = soloPorAsignar ? 'por_asignar' : 'activo';
        return inicial && !cumpleEstado(inicial, pedido) ? 'todos' : pedido;
    });
    const [filtro, setFiltro] = useState('');
    const campoFiltro = useRef<HTMLInputElement>(null);
    const campoBusqueda = useRef<HTMLInputElement>(null);
    const { destino, navegando } = useNavegando();
    const gradoDestino = Number(destino?.get('grado')) || gradoId;
    const anioDestino = Number(destino?.get('anio')) || anio;
    // La pestaña de la jornada sabatina (?jornada=sabatina): los ciclos de todos los grados juntos.
    const enSabatina = navegando ? destino?.get('jornada') === 'sabatina' : sabatina.elegida;

    // activos, nuevos y cupos llegan como texto (son SUM en MySQL). Orden: por sede y luego por código.
    const grupos = useMemo(
        () =>
            gruposServidor
                .map((g) => ({ ...g, activos: Number(g.activos), nuevos: Number(g.nuevos), cupos: Number(g.cupos) }))
                .sort(
                    (a, b) =>
                        sedeInfo(a.sede_codigo).orden - sedeInfo(b.sede_codigo).orden || a.codigo.localeCompare(b.codigo, 'es', { numeric: true }),
                ),
        [gruposServidor],
    );
    const grado = enSabatina ? gradoSabatina(sabatina) : grados.find((g) => g.id === (navegando ? gradoDestino : gradoId));
    const grupo = grupos.find((g) => g.id === grupoId);
    // Promover: solo desde el año en curso y con permiso.
    const { auth } = usePage<SharedData>().props;
    const anioEnCurso = anios.find((a) => a.estado === 'activo')?.anio ?? null;
    // El año siguiente, ya planeado (después de promover): en él también se trabaja (deshabilitar,
    // cambiar de grupo, corregir la promoción), aunque desde él no se promueve.
    const anioPlaneado = anios.find((a) => a.anio === anio)?.estado === 'planeado';
    const anioAbierto = anio === anioEnCurso || anioPlaneado;
    // En la sabatina no: se promueve (y se deshace) desde el grado de cada ciclo, que pasa al ciclo siguiente.
    const promueve = puedePromover(auth) && anio === anioEnCurso && !sabatina.elegida;
    // Deshacer promoción: desde el año en curso (grado de origen) o desde el año siguiente (grado destino).
    const deshace = puedePromover(auth) && anioEnCurso !== null && (anio === anioEnCurso || anio === anioEnCurso + 1) && !sabatina.elegida;
    const siguienteDe = (g?: Grado) => (g ? grados.find((x) => x.numero === g.numero + 1) : undefined);
    const porPromover = useMemo(() => estudiantes.filter((e) => e.estado === 'activo' && !e.promovido_a).length, [estudiantes]);

    const buscadas = useMemo(() => palabras(filtro), [filtro]);
    const delAlcance = useMemo(() => estudiantes.filter((e) => grupoId === null || e.grupo_id === grupoId), [estudiantes, grupoId]);
    const conTexto = useMemo(() => delAlcance.filter((e) => cumpleTexto(e, buscadas)), [delAlcance, buscadas]);
    const visibles = useMemo(() => conTexto.filter((e) => cumpleEstado(e, estado)), [conTexto, estado]);
    const ids = useMemo(() => visibles.map((e) => e.id), [visibles]);
    const conteos = useMemo(
        () => ({
            activo: conTexto.filter((e) => cumpleEstado(e, 'activo')).length,
            por_asignar: conTexto.filter((e) => cumpleEstado(e, 'por_asignar')).length,
            inactivo: conTexto.filter((e) => cumpleEstado(e, 'inactivo')).length,
            todos: conTexto.length,
        }),
        [conTexto],
    );
    const total = useMemo(() => delAlcance.filter((e) => cumpleEstado(e, estado)).length, [delAlcance, estado]);

    const faltaEn = (id: number) => estudiantes.some((e) => e.grupo_id === id && e.por_asignar !== null);

    // Marcar varios en la lista para promoverlos (solo en el año en curso) o cambiarlos de grupo a la vez
    // (también en el planeado).
    const marcaPromover = puedePromover(auth) && anio === anioEnCurso;
    const marcaCambiar = auth.puedeEditarDatos && anioAbierto;
    const [marcados, setMarcados] = useState<ReadonlySet<number>>(() => new Set());
    // Otro grado, año, sede o la sabatina: se empieza sin marcas.
    useEffect(() => setMarcados(new Set()), [anio, gradoId, sede, sabatina.elegida]);
    // Lo que se hace es con los marcados que se ven ahora (no con los que quedaron ocultos por un filtro).
    const marcadosVisibles = useMemo(() => visibles.filter((e) => marcados.has(e.id)), [visibles, marcados]);
    // Estable: las filas (memorizadas) solo se vuelven a pintar si cambia su propia marca.
    const marcarUno = useCallback(
        (id: number) =>
            setMarcados((antes) => {
                const nuevo = new Set(antes);
                if (nuevo.has(id)) nuevo.delete(id);
                else nuevo.add(id);
                return nuevo;
            }),
        [],
    );
    const marcar = useMemo(
        () => ({
            marcados,
            onUno: marcarUno,
            onTodos: (todos: boolean) =>
                setMarcados((antes) => {
                    const nuevo = new Set(antes);
                    for (const e of visibles) {
                        if (todos) nuevo.add(e.id);
                        else nuevo.delete(e.id);
                    }
                    return nuevo;
                }),
        }),
        [marcados, marcarUno, visibles],
    );
    // Las columnas que no distinguen nada en el grado no se muestran. En el año planeado sí la jornada si a
    // alguien le falta (6.º llega sin grupo), y en media la técnica siempre: es lo que hay que asignar.
    const conTecnica = !enSabatina && (grado?.numero ?? 0) >= 10;
    const columnas = useMemo(
        () => ({
            jornada: new Set(grupos.map((g) => g.jornada)).size > 1 || (anioPlaneado && estudiantes.some((e) => !e.jornada)),
            modalidad: conTecnica || estudiantes.some((e) => e.modalidad),
            todosNuevos: estudiantes.length > 0 && estudiantes.every((e) => e.condicion === 'nuevo'),
            sinGrupo: estudiantes.some((e) => e.por_asignar === 'grupo'),
            jornadaPorAsignar: anioPlaneado,
            tecnicaPorAsignar: anioPlaneado && conTecnica,
        }),
        [grupos, estudiantes, anioPlaneado, conTecnica],
    );

    const ficha = useListaConFicha({
        visibles: ids,
        detalleId: detalle?.estudiante.id ?? null,
        inicial: inicial?.id ?? null,
        datosRecarga: sabatina.elegida ? { anio, jornada: 'sabatina' } : { anio, grado: gradoId ?? undefined },
        campoFiltro,
        filtro,
        limpiarFiltro: () => setFiltro(''),
        campoAtajo: campoBusqueda,
        campoPropio: campoBusqueda,
    });

    const irAResultado = (r: Resultado) => {
        // Sin matrícula en este año: no está en ningún grado, se abre su ficha completa.
        if (r.grado_id === null) return router.visit(`/estudiantes/${r.id}`);
        // En la sabatina, si es de un ciclo (está en la lista) se abre aquí; si no, se va a su grado.
        const enLista = sabatina.elegida && estudiantes.some((x) => x.id === r.id);
        // Si está en otra sede que la filtrada, se quita el filtro para poder mostrarlo.
        const otraSede = !!sede && r.sede_codigo !== sede;
        if ((!enLista && r.grado_id !== gradoId) || otraSede)
            return router.get('/estudiantes', { anio, grado: r.grado_id, ver: r.id, ...(sede && !otraSede ? { sede } : {}) });
        const e = estudiantes.find((x) => x.id === r.id);
        if (!e) return;
        if (grupoId !== null && grupoId !== e.grupo_id) setGrupoId(null);
        if (!cumpleEstado(e, estado)) setEstado('todos');
        setFiltro('');
        ficha.elegir(e.id, { abrir: true, centrar: true });
    };

    return (
        <PanelLayout titulo="Estudiantes" completa>
            <Cabecera
                anios={anios}
                anio={anioDestino}
                sedes={sedes}
                todasLasSedes={todasLasSedes}
                sede={sede}
                grados={grados}
                gradoId={gradoDestino}
                sabatina={{ ...sabatina, elegida: enSabatina }}
                totales={totales}
                porAsignar={porAsignar}
                busqueda={busqueda}
                entrada={campoBusqueda}
                onElegir={irAResultado}
            />

            {navegando ? (
                <TarjetasEsqueleto n={Number(grado?.grupos ?? 4)} />
            ) : (
                <TableroGrupos
                    grupos={grupos}
                    estudiantes={estudiantes}
                    grupoId={grupoId}
                    anio={anio}
                    vacio={
                        enSabatina && (
                            <span className="whitespace-normal">
                                Aún no hay estudiantes de la jornada sabatina en {anio}.{' '}
                                {puede(auth, 'importar-datos') ? (
                                    <Link href="/dashboard?tipo=ciclos" className="font-semibold text-[#1E3A7B] underline-offset-2 hover:underline">
                                        Cárgalos en Importar datos → Sabatinos (ciclos)
                                    </Link>
                                ) : (
                                    'Se cargan en Importar datos → Sabatinos (ciclos).'
                                )}
                            </span>
                        )
                    }
                    onElegir={(id) => {
                        setGrupoId(id);
                        // A los de ese grupo no les falta nada (los sin grupo no están en ninguna tarjeta): se ven sus activos.
                        if (estado === 'por_asignar' && id !== null && !faltaEn(id)) setEstado('activo');
                        ficha.alInicio();
                    }}
                />
            )}

            <div className="relative mt-1.5 flex min-h-[420px] flex-col lg:min-h-0 lg:flex-1 lg:flex-row [@media(min-height:860px)]:mt-3">
                <ListaEstudiantes
                    cargando={navegando}
                    grado={grado}
                    grupos={grupos}
                    grupo={grupo}
                    estado={estado}
                    conteos={conteos}
                    hayPorAsignar={estudiantes.some((e) => e.por_asignar !== null)}
                    filtro={filtro}
                    buscadas={buscadas}
                    total={total}
                    filas={visibles}
                    columnas={columnas}
                    seleccion={ficha.seleccion}
                    lista={ficha.lista}
                    campoFiltro={campoFiltro}
                    onEstado={(e) => {
                        setEstado(e);
                        // Y al revés: si en el grupo elegido no falta nadie, se ven los del grado.
                        if (e === 'por_asignar' && grupoId !== null && !faltaEn(grupoId)) setGrupoId(null);
                        ficha.alInicio();
                    }}
                    onFiltro={(texto) => {
                        setFiltro(texto);
                        ficha.alInicio();
                    }}
                    onQuitarGrupo={() => setGrupoId(null)}
                    onQuitarFiltros={() => {
                        setFiltro('');
                        setGrupoId(null);
                        setEstado('activo');
                    }}
                    onFila={ficha.abrirFila}
                    marcar={(marcaPromover || marcaCambiar) && !navegando ? marcar : undefined}
                    barraMarcados={
                        (marcaPromover || marcaCambiar) && (
                            <BarraSeleccion
                                anio={anio}
                                marcados={navegando ? [] : marcadosVisibles}
                                puedePromover={marcaPromover}
                                puedeCambiar={marcaCambiar}
                                tecnicas={marcaCambiar && conTecnica ? modalidades : null}
                                gruposDestino={gruposDestino}
                                enSabatina={enSabatina}
                                onLimpiar={() => setMarcados(new Set())}
                            />
                        )
                    }
                    acciones={
                        grado &&
                        !navegando && (
                            <>
                                {/* Informe del año y la sede que se están viendo (vista previa para guardar en PDF); allí se elige el grado. */}
                                {puede(auth, 'informes') && (
                                    <Link
                                        href={`/informes/matricula?anio=${anio}${sede ? `&sede=${encodeURIComponent(sede)}` : ''}`}
                                        title="Informe"
                                        className={botonBarra}
                                    >
                                        <FileText className="size-4" />
                                        <span className={nombreBarra}>Informe</span>
                                    </Link>
                                )}
                                {/* El libro de matrícula en Excel: el de la sede que se está viendo o, sin sede elegida, se escoge. */}
                                {sede ? (
                                    libroSedes.includes(sede) && (
                                        <a href={urlLibro(anio, sede)} title="Libro de matrícula en Excel" className={botonBarra}>
                                            <FileSpreadsheet className="size-4" />
                                            <span className={nombreBarra}>Excel</span>
                                        </a>
                                    )
                                ) : (
                                    <ExportarExcel anio={anio} sedes={sedes} libro={libroSedes} compacto />
                                )}
                                {puede(auth, 'constancias') && (
                                    <BotonConstancias anio={anio} grado={grado} grupo={grupo} sede={sede} sedes={sedes} sabatina={sabatina.elegida} />
                                )}
                                {/* Undécimo: las actas de grado y los diplomas, cada uno con el formato de su modalidad.
                                    En la sabatina, las del Ciclo VI (bachillerato académico por ciclos). */}
                                {(sabatina.elegida ? sabatina.graduandos > 0 : grado.numero === 11) && puede(auth, 'actas-grado') && (
                                    <Link
                                        href={`/actas-grado?anio=${anio}${sabatina.elegida ? '&programa=ciclos' : ''}`}
                                        title={sabatina.elegida ? 'Actas de grado del Ciclo VI' : 'Actas de grado'}
                                        className={botonBarra}
                                    >
                                        <GraduationCap className="size-4" />
                                        <span className={nombreBarra}>Actas de grado</span>
                                    </Link>
                                )}
                                {/* Transición tiene boletín de texto: escribirlo e imprimirlo (también los docentes). */}
                                {grado.numero === 0 && anio === anioEnCurso && puede(auth, 'escribir-boletines') && (
                                    <Link href={`/boletines${grupo ? `?grupo=${grupo.id}` : ''}`} title="Boletines" className={botonBarra}>
                                        <NotebookPen className="size-4" />
                                        <span className={nombreBarra}>Boletines</span>
                                    </Link>
                                )}
                                {/* Los cupos se editan en cualquier año (también en el planeado, después de promover). */}
                                {puedeEditarCupos(auth) && <BotonCupos grado={grado} grupos={grupos} anio={anio} />}
                                {promueve && (
                                    <BotonPromover
                                        anio={anio}
                                        grado={grado}
                                        siguiente={siguienteDe(grado)}
                                        pendientes={porPromover}
                                        sede={sedes.find((s) => s.codigo === sede)}
                                        grupos={grupos}
                                        gruposDestino={gruposDestino}
                                        estudiantes={estudiantes}
                                    />
                                )}
                                {deshace && (
                                    <BotonDeshacer
                                        anio={anio}
                                        grado={grado}
                                        sede={sedes.find((s) => s.codigo === sede)}
                                        grupos={grupos}
                                        esAnioEnCurso={anio === anioEnCurso}
                                    />
                                )}
                            </>
                        )
                    }
                />

                <FichaEstudiante
                    ficha={detalle}
                    abierta={ficha.abierta}
                    cargando={ficha.cargando}
                    posicion={ficha.posicion}
                    total={visibles.length}
                    panel={ficha.panel}
                    onCerrar={ficha.cerrar}
                    onMover={ficha.mover}
                    anioAbierto={anioAbierto ? { anio, planeado: anioPlaneado } : null}
                    grados={grados}
                />
            </div>

            <VeloFicha abierta={ficha.abierta} />
        </PanelLayout>
    );
}
