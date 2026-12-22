import { Esqueleto, FilasEsqueleto } from '@/components/esqueleto';
import { MarcaExtraedad } from '@/components/estudiantes/alerta-edad';
import { Marca, PuntoSede, Resaltado, sedeInfo } from '@/components/estudiantes/etiquetas';
import { Casilla } from '@/components/estudiantes/seleccion';
import { type Estudiante, type FiltroEstado, type Grado, type Grupo, telefono } from '@/lib/estudiantes';
import { cn } from '@/lib/utils';
import { ChevronRight, ListFilter, X } from 'lucide-react';
import { type ReactNode, type RefObject, memo, useMemo } from 'react';

const alto = '[@media(min-height:860px)]';

/** En el año planeado lo que falta (la jornada de 6.º, la técnica de media) se dice «Por asignar». */
type Columnas = {
    jornada: boolean;
    modalidad: boolean;
    todosNuevos: boolean;
    /** Hay activos sin grupo: las columnas Grupo y Jornada se ensanchan para decirlo. */
    sinGrupo?: boolean;
    jornadaPorAsignar?: boolean;
    tecnicaPorAsignar?: boolean;
};

type Props = {
    /** Llegando otro grado o año: se ven las columnas con filas en esqueleto. */
    cargando: boolean;
    grado: Grado | undefined;
    grupos: Grupo[];
    grupo: Grupo | undefined;
    estado: FiltroEstado;
    conteos: Record<FiltroEstado, number>;
    /** Hay alguien por asignar en lo que se ve: aparece su filtro. */
    hayPorAsignar: boolean;
    filtro: string;
    buscadas: string[];
    total: number;
    filas: Estudiante[];
    columnas: Columnas;
    seleccion: number | null;
    lista: RefObject<HTMLDivElement | null>;
    campoFiltro: RefObject<HTMLInputElement | null>;
    onEstado: (e: FiltroEstado) => void;
    onFiltro: (texto: string) => void;
    onQuitarGrupo: () => void;
    onQuitarFiltros: () => void;
    onFila: (id: number) => void;
    /** Botones al final de la barra (p. ej. Promover). */
    acciones?: ReactNode;
    /** Marcar varios para hacer algo con todos (promover, cambiar de grupo): sin esto, no hay casillas. */
    marcar?: Marcar;
    /** La barra con lo que se hace con los marcados (flota al pie de la lista). */
    barraMarcados?: ReactNode;
};

/** Las casillas de la lista: quiénes están marcados y cómo marcar uno o todos los de la vista. */
export type Marcar = { marcados: ReadonlySet<number>; onUno: (id: number) => void; onTodos: (marcar: boolean) => void };

const opcionesEstado: { clave: FiltroEstado; nombre: string; titulo?: string }[] = [
    { clave: 'activo', nombre: 'Activos' },
    { clave: 'por_asignar', nombre: 'Por asignar', titulo: 'Activos que aún no tienen grupo o, en 10.º y 11.º, técnica' },
    { clave: 'inactivo', nombre: 'Retirados', titulo: 'Retirados, cancelados y trasladados' },
    { clave: 'todos', nombre: 'Todos' },
];

const suma = (lista: Grupo[], clave: 'activos' | 'cupos' | 'nuevos') => lista.reduce((s, g) => s + g[clave], 0);
const Cifra = ({ children, className }: { children: ReactNode; className?: string }) => (
    <b className={cn('font-semibold text-[#16223F] tabular-nums', className)}>{children}</b>
);
const Sep = () => (
    <span aria-hidden className="mx-1 text-[#8C97B3]">
        ·
    </span>
);

/** Tercera franja: la lista del grado (o del grupo elegido) con sus filtros. */
export function ListaEstudiantes(p: Props) {
    const hayTexto = p.buscadas.length > 0;
    // «Por asignar» solo si hay a quién (o si ya se eligió: al terminar de asignar no desaparece de golpe).
    const estados = opcionesEstado.filter((o) => o.clave !== 'por_asignar' || p.hayPorAsignar || p.estado === 'por_asignar');
    // Con marcados, la barra flota al pie de la lista: se deja lugar para ver la última fila.
    const conMarcados = !!p.marcar && p.filas.some((e) => p.marcar!.marcados.has(e.id));

    return (
        <section
            aria-label="Lista de estudiantes"
            aria-busy={p.cargando}
            // @container/lista: los botones de la barra muestran su nombre según el ancho de la lista (ver estudiantes/barra.ts).
            className="@container/lista relative flex min-h-[420px] min-w-0 flex-1 flex-col overflow-hidden rounded-[28px] border border-[#E6EBF4] bg-white lg:min-h-0"
        >
            <div
                className={`flex shrink-0 flex-col gap-2.5 border-b border-[#EEF2F9] px-4 py-2.5 md:min-h-[42px] md:flex-row md:flex-wrap md:items-center md:gap-x-4 md:gap-y-1.5 md:px-5 md:py-1 ${alto}:md:min-h-12`}
            >
                <Alcance cargando={p.cargando} grado={p.grado} grupos={p.grupos} grupo={p.grupo} onQuitarGrupo={p.onQuitarGrupo} />

                <div role="group" aria-label="Estado" className="flex shrink-0 gap-0.5 rounded-[11px] bg-[#F1F4FA] p-[3px] max-sm:flex-wrap">
                    {estados.map((o) => {
                        const activo = p.estado === o.clave;
                        return (
                            <button
                                key={o.clave}
                                type="button"
                                aria-pressed={activo}
                                title={o.titulo}
                                onClick={() => p.onEstado(o.clave)}
                                className={cn(
                                    'focus-visible:outline-foco flex h-[30px] cursor-pointer items-center gap-1.5 rounded-[8px] px-2.5 text-sm font-medium whitespace-nowrap transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-solid',
                                    activo ? 'bg-white text-[#1E3A7B] shadow-[0_1px_3px_rgba(22,34,63,0.12)]' : 'text-[#56627F] hover:text-[#16223F]',
                                )}
                            >
                                {o.nombre}
                                {p.cargando ? (
                                    <Esqueleto className="h-3 w-5" />
                                ) : (
                                    <span className={cn('tabular-nums', activo ? 'text-[#4863B8]' : 'text-[#5E6983]')}>{p.conteos[o.clave]}</span>
                                )}
                            </button>
                        );
                    })}
                </div>

                {/* Las teclas, solo si sobra espacio (con los botones con nombre ya no). */}
                <p className="ml-auto hidden shrink-0 items-center gap-1.5 text-[12px] text-[#5E6983] @min-[1360px]/lista:flex @min-[1640px]/lista:hidden">
                    <Tecla>↑</Tecla>
                    <Tecla>↓</Tecla>
                    <span>moverse</span>
                    <Tecla className="ml-1.5 px-1">Enter</Tecla>
                    <span>ver ficha</span>
                </p>

                <div className="relative md:ml-auto md:w-[180px] md:shrink-0 xl:w-[220px] 2xl:w-[260px] @min-[1360px]/lista:ml-0">
                    <ListFilter className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-[#5E6983]" />
                    <input
                        ref={p.campoFiltro}
                        type="search"
                        autoComplete="off"
                        spellCheck={false}
                        value={p.filtro}
                        onChange={(e) => p.onFiltro(e.target.value)}
                        placeholder="Filtrar esta lista"
                        aria-label="Filtrar la lista por nombre, documento o acudiente"
                        aria-describedby="filtro-cuenta"
                        data-filtro
                        className={cn(
                            'border-borde-campo focus:border-foco h-9 w-full rounded-[12px] border-[1.5px] bg-white pl-9 text-sm transition outline-none placeholder:text-[#6B7690] hover:border-[#56627F] focus:ring-4 focus:ring-[#DCE5F8] [&::-webkit-search-cancel-button]:hidden',
                            hayTexto ? 'pr-[84px]' : 'pr-3',
                        )}
                    />
                    <span
                        id="filtro-cuenta"
                        aria-live="polite"
                        className="pointer-events-none absolute top-1/2 right-9 -translate-y-1/2 text-[13px] whitespace-nowrap text-[#56627F] tabular-nums"
                    >
                        {hayTexto && `${p.filas.length} de ${p.total}`}
                    </span>
                    {p.filtro && (
                        <button
                            type="button"
                            onClick={() => {
                                p.onFiltro('');
                                p.campoFiltro.current?.focus();
                            }}
                            aria-label="Quitar el filtro de texto"
                            className="absolute top-1/2 right-1.5 flex size-7 -translate-y-1/2 items-center justify-center rounded-lg text-[#56627F] after:absolute after:-inset-1.5 hover:bg-[#EEF2FB] hover:text-[#16223F]"
                        >
                            <X className="size-4" />
                        </button>
                    )}
                </div>
                {p.acciones}
            </div>

            <div
                ref={p.lista}
                className={cn(
                    'relative min-h-0 flex-1 overflow-y-auto overscroll-contain [scrollbar-color:#C4D2F1_transparent] [scrollbar-width:thin]',
                    conMarcados && 'pb-20',
                )}
            >
                <Tabla
                    cargando={p.cargando}
                    filas={p.filas}
                    columnas={p.columnas}
                    seleccion={p.seleccion}
                    buscadas={p.buscadas}
                    onFila={p.onFila}
                    marcar={p.marcar}
                />
                {p.filas.length === 0 &&
                    !p.cargando &&
                    (p.estado === 'por_asignar' && p.total === 0 ? (
                        <Vacio
                            titulo="No queda nadie por asignar aquí"
                            texto="Todos los activos tienen lo que les faltaba."
                            onQuitar={p.onQuitarFiltros}
                        />
                    ) : p.grupos.length === 0 && p.total === 0 ? (
                        <Vacio titulo={`${p.grado?.nombre ?? 'Este grado'} no tiene estudiantes matriculados este año`} />
                    ) : (
                        <Vacio
                            titulo="Nadie coincide con los filtros"
                            texto={p.filtro ? `No hay resultados para «${p.filtro.trim()}» en esta vista.` : 'Prueba con otro estado o grupo.'}
                            onQuitar={p.onQuitarFiltros}
                        />
                    ))}
            </div>
            {p.barraMarcados}
        </section>
    );
}

/** Qué se está mirando (el grado o un grupo) y sus cifras de cupos. */
function Alcance({
    cargando,
    grado,
    grupos,
    grupo,
    onQuitarGrupo,
}: {
    cargando: boolean;
    grado: Grado | undefined;
    grupos: Grupo[];
    grupo: Grupo | undefined;
    onQuitarGrupo: () => void;
}) {
    const nombre = grado?.nombre ?? 'Grado';
    const alcance = grupo ? [grupo] : grupos;
    const activos = suma(alcance, 'activos');
    const cupos = suma(alcance, 'cupos');
    const nuevos = suma(alcance, 'nuevos');
    const libres = cupos - activos;
    const variasSedes = new Set(grupos.map((g) => g.sede_codigo)).size > 1;

    if (cargando) {
        return (
            <div className="flex min-w-0 items-center gap-x-2.5 md:flex-1 @max-[1100px]/lista:basis-full">
                <h2 className="min-w-0 truncate text-[16px] font-semibold tracking-[-0.01em]">{nombre}</h2>
                <Esqueleto className="h-3 w-52" />
            </div>
        );
    }

    return (
        // md:flex-1: ocupa lo que sobra y se acortan las cifras antes de que los botones bajen de línea; el
        // nombre del grado y el grupo elegido no se acortan (md:min-w-fit), así no quedan debajo de los
        // filtros. Si la lista es angosta, va sola en la primera línea y los botones debajo.
        <div className="flex min-w-0 flex-wrap items-center gap-x-2.5 gap-y-1 md:min-w-fit md:flex-1 md:flex-nowrap @max-[1100px]/lista:basis-full">
            {grupo ? (
                <>
                    <button
                        type="button"
                        onClick={onQuitarGrupo}
                        title="Ver todo el grado"
                        className="cursor-pointer text-[16px] font-semibold tracking-[-0.01em] whitespace-nowrap text-[#56627F] transition hover:text-[#1E3A7B]"
                    >
                        {nombre}
                    </button>
                    <ChevronRight className="size-4 shrink-0 text-[#8C97B3]" />
                    <span className="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full bg-[#EEF2FB] pr-1 pl-3 text-[14px] text-[#1E3A7B] ring-1 ring-[#D3DDF3]">
                        <span className="font-semibold">{grupo.codigo}</span>
                        {variasSedes && <span className="text-[#3E4A68]">· {sedeInfo(grupo.sede_codigo).corto}</span>}
                        <button
                            type="button"
                            onClick={onQuitarGrupo}
                            aria-label="Quitar el filtro de grupo y ver todo el grado"
                            title="Ver todo el grado"
                            className="relative flex size-6 cursor-pointer items-center justify-center rounded-full after:absolute after:-inset-2 hover:bg-white"
                        >
                            <X className="size-3.5" />
                        </button>
                    </span>
                </>
            ) : (
                <h2 className="min-w-0 truncate text-[16px] font-semibold tracking-[-0.01em]">{nombre}</h2>
            )}
            {alcance.length > 0 && (
                // md:w-0 + md:grow: no pide ancho propio, toma el que quede.
                <p className="min-w-0 text-[14px] text-[#56627F] md:w-0 md:grow md:truncate">
                    <Cifra>{activos}</Cifra> de {cupos} cupos
                    <Sep />
                    {libres >= 0 ? (
                        <>
                            <Cifra>{libres}</Cifra> libre{libres === 1 ? '' : 's'}
                        </>
                    ) : (
                        <>
                            <Cifra className="text-[#B42318]">{-libres}</Cifra> <span className="text-[#B42318]">sobre el cupo</span>
                        </>
                    )}
                    <Sep />
                    {nuevos === 0 ? (
                        'sin nuevos'
                    ) : nuevos === activos ? (
                        'todos nuevos'
                    ) : (
                        <span className="inline-flex items-baseline gap-1.5">
                            <span
                                aria-hidden
                                className="inline-block size-2 translate-y-[-1px] rounded-[2px] bg-[#B3C4EE]"
                                title="Tramo claro de la barra"
                            />
                            <Cifra>{nuevos}</Cifra> nuevos
                        </span>
                    )}
                </p>
            )}
        </div>
    );
}

export const Tecla = ({ children, className }: { children: ReactNode; className?: string }) => (
    <kbd
        className={cn(
            'flex h-5 min-w-5 items-center justify-center rounded-[5px] border border-[#E3E9F6] bg-[#F5F7FC] font-sans text-[12px] text-[#3E4A68]',
            className,
        )}
    >
        {children}
    </kbd>
);

type Columna = {
    titulo: string;
    ancho: string;
    visible?: string;
    extra?: string;
    /** Ancho de la barra en el esqueleto; null: celda vacía; sin él, variable. */
    barra?: string | null;
    celda: (e: Estudiante, i: number, elegida: boolean, buscadas: string[]) => ReactNode;
};

const guion = <span className="text-[#6B7690]">—</span>;
const pastillaFalta = 'rounded-full bg-[#FFF6E5] px-2 py-0.5 text-[12.5px] font-medium whitespace-nowrap text-[#7A4B00]';
const porAsignar = <span className={pastillaFalta}>Por asignar</span>;

/** Las columnas que no distinguen nada en el grado (una jornada, sin modalidad) no aparecen. La sede, siempre: dice de dónde es cada uno. */
function armarColumnas(c: Columnas): Columna[] {
    const columnas: (Columna | false)[] = [
        {
            titulo: '#',
            ancho: 'w-12',
            visible: 'hidden sm:table-cell',
            extra: 'pr-2 pl-5 text-right',
            barra: 'ml-auto w-4',
            celda: (_e, i) => <span className="text-[13px] text-[#5E6983] tabular-nums">{i + 1}</span>,
        },
        {
            titulo: 'Estudiante',
            ancho: '',
            extra: 'max-sm:pl-4',
            celda: (e, _i, elegida, b) => (
                <span className="flex min-w-0 items-baseline gap-2">
                    <span
                        className={cn(
                            'block truncate font-medium',
                            elegida ? 'text-[#1E3A7B]' : e.estado !== 'activo' ? 'text-[#56627F]' : 'text-[#16223F]',
                        )}
                        title={e.nombre}
                    >
                        <Resaltado texto={e.nombre} buscadas={b} />
                    </span>
                    <MarcaExtraedad alerta={e.edad} />
                    {e.promovido_a && (
                        <span className="shrink-0 text-[12px] font-medium text-[#4863B8] tabular-nums" title={`Promovido a ${e.promovido_a}`}>
                            → {e.promovido_a}
                        </span>
                    )}
                </span>
            ),
        },
        {
            titulo: 'Documento',
            ancho: 'w-[172px]',
            visible: 'hidden md:table-cell',
            barra: 'w-28',
            celda: (e, _i, _el, b) => (
                <span className="whitespace-nowrap text-[#3E4A68] tabular-nums">
                    <span className="mr-1.5 text-[13px] text-[#56627F]">{e.tipo_documento}</span>
                    <Resaltado texto={e.numero_documento} buscadas={b} />
                </span>
            ),
        },
        {
            titulo: 'Grupo',
            ancho: c.sinGrupo ? 'w-[108px]' : 'w-[76px]',
            barra: 'w-9',
            celda: (e) =>
                e.por_asignar === 'grupo' ? (
                    <span className={pastillaFalta}>Sin grupo</span>
                ) : (
                    <span className="font-semibold text-[#16223F] tabular-nums">{e.grupo ?? '—'}</span>
                ),
        },
        {
            titulo: 'Sede',
            ancho: 'w-[148px]',
            visible: 'hidden sm:table-cell',
            barra: 'w-20',
            celda: (e) => (
                <span className="flex min-w-0 items-center gap-2 text-[#3E4A68]" title={e.sede}>
                    <PuntoSede codigo={e.sede_codigo} />
                    <span className="truncate">{sedeInfo(e.sede_codigo).corto}</span>
                </span>
            ),
        },
        c.jornada && {
            titulo: 'Jornada',
            ancho: c.sinGrupo ? 'w-[108px]' : 'w-[92px]',
            visible: 'hidden lg:table-cell',
            barra: 'w-12',
            celda: (e) =>
                e.jornada ? (
                    <span className={e.jornada === 'Tarde' ? 'font-medium text-[#8A5A0B]' : 'text-[#3E4A68]'}>{e.jornada}</span>
                ) : c.jornadaPorAsignar ? (
                    porAsignar
                ) : (
                    guion
                ),
        },
        c.modalidad && {
            titulo: 'Modalidad',
            ancho: 'w-[140px]',
            visible: 'hidden lg:table-cell',
            barra: 'w-20',
            celda: (e) =>
                e.modalidad ? <span className="block truncate text-[#3E4A68]">{e.modalidad}</span> : c.tecnicaPorAsignar ? porAsignar : guion,
        },
        {
            titulo: 'Acudiente',
            ancho: '',
            visible: 'hidden md:table-cell',
            celda: (e, _i, _el, b) =>
                e.acudiente ? (
                    <span className="block truncate text-[#3E4A68]" title={e.acudiente}>
                        <Resaltado texto={e.acudiente} buscadas={b} />
                    </span>
                ) : (
                    guion
                ),
        },
        {
            titulo: 'Teléfono',
            ancho: 'w-[136px]',
            visible: 'hidden sm:table-cell',
            barra: 'w-24',
            celda: (e) =>
                e.telefono ? (
                    <a
                        href={`tel:${e.telefono}`}
                        onClick={(ev) => ev.stopPropagation()} // llamar no cambia de estudiante
                        className="whitespace-nowrap text-[#3E4A68] tabular-nums decoration-[#8C97B3] underline-offset-4 hover:text-[#1E3A7B] hover:underline"
                    >
                        {telefono(e.telefono)}
                    </a>
                ) : (
                    guion
                ),
        },
        {
            titulo: 'Situación',
            ancho: 'w-[104px] sm:w-[120px]',
            extra: 'pr-4 sm:pr-5',
            barra: null,
            // Solo lo que se sale de "activo y antiguo".
            celda: (e) =>
                e.estado !== 'activo' ? (
                    <Marca valor={e.estado} />
                ) : e.condicion === 'repitente' ? (
                    <Marca valor="repitente" />
                ) : e.condicion === 'nuevo' && !c.todosNuevos ? (
                    <Marca valor="nuevo" />
                ) : null,
        },
    ];
    return columnas.filter((x): x is Columna => x !== false);
}

export const th = `sticky top-0 z-10 h-[30px] border-b border-[#E3E9F6] bg-white/95 px-3 text-left align-middle text-[12px] font-semibold tracking-[0.06em] text-[#56627F] uppercase backdrop-blur ${alto}:h-9`;
export const td = `h-9 border-b border-[#EEF2F9] px-3 align-middle transition-colors duration-150 ${alto}:h-10`;

const celdaCasilla = 'w-10 pr-0 pl-4 sm:pl-5';

function Tabla({
    cargando,
    filas,
    columnas,
    seleccion,
    buscadas,
    onFila,
    marcar,
}: {
    cargando: boolean;
    filas: Estudiante[];
    columnas: Columnas;
    seleccion: number | null;
    buscadas: string[];
    onFila: (id: number) => void;
    marcar?: Marcar;
}) {
    const cols = useMemo(() => armarColumnas(columnas), [columnas]);
    const cuantos = marcar ? filas.filter((e) => marcar.marcados.has(e.id)).length : 0;
    const todos = filas.length > 0 && cuantos === filas.length;

    return (
        <table className="w-full table-fixed border-separate border-spacing-0 text-sm">
            <thead>
                <tr>
                    {marcar && (
                        <th scope="col" className={cn(th, celdaCasilla)}>
                            <Casilla
                                marcada={todos}
                                intermedia={cuantos > 0 && !todos}
                                etiqueta={todos ? 'Quitar las marcas de toda la lista' : 'Marcar a todos los de la lista'}
                                onCambio={() => marcar.onTodos(!todos)}
                            />
                        </th>
                    )}
                    {cols.map((k) => (
                        <th key={k.titulo} scope="col" className={cn(th, k.ancho, k.visible, k.extra)}>
                            {k.titulo === '#' ? (
                                <>
                                    <span className="sr-only">Número de lista</span>#
                                </>
                            ) : (
                                k.titulo
                            )}
                        </th>
                    ))}
                </tr>
            </thead>
            {cargando ? (
                <FilasEsqueleto
                    celdas={[
                        ...(marcar ? [{ clase: cn(td, celdaCasilla), barra: null }] : []),
                        ...cols.map((k) => ({ clase: cn(td, k.visible, k.extra), barra: k.barra })),
                    ]}
                />
            ) : (
                <tbody>
                    {filas.map((e, i) => (
                        <Fila
                            key={e.id}
                            estudiante={e}
                            indice={i}
                            columnas={cols}
                            elegida={e.id === seleccion}
                            buscadas={buscadas}
                            onFila={onFila}
                            marcado={marcar ? marcar.marcados.has(e.id) : undefined}
                            onMarcar={marcar?.onUno}
                        />
                    ))}
                </tbody>
            )}
        </table>
    );
}

/** Memorizada: al recorrer con ↑ ↓ solo se vuelven a pintar la fila que se deja y la que se elige. */
const Fila = memo(function Fila({
    estudiante: e,
    indice,
    columnas,
    elegida,
    buscadas,
    onFila,
    marcado,
    onMarcar,
}: {
    estudiante: Estudiante;
    indice: number;
    columnas: Columna[];
    elegida: boolean;
    buscadas: string[];
    onFila: (id: number) => void;
    /** Sin casillas: undefined. */
    marcado?: boolean;
    onMarcar?: (id: number) => void;
}) {
    const fondo = elegida ? 'bg-[#EEF2FB]' : marcado ? 'bg-[#F5F8FE] group-hover:bg-[#EEF3FC]' : 'group-hover:bg-[#F7F9FD]';
    return (
        <tr
            data-fila={e.id}
            tabIndex={elegida ? 0 : -1}
            aria-selected={elegida}
            onClick={() => onFila(e.id)}
            className={`group cursor-pointer scroll-mt-[30px] outline-none ${alto}:scroll-mt-9`}
        >
            {marcado !== undefined && onMarcar && (
                <td
                    className={cn(
                        td,
                        celdaCasilla,
                        fondo,
                        elegida && 'shadow-[inset_3px_0_0_#1E3A7B]',
                        'group-focus-visible:shadow-[inset_3px_0_0_#1E3A7B]',
                    )}
                >
                    <Casilla marcada={marcado} etiqueta={`Marcar a ${e.nombre}`} onCambio={() => onMarcar(e.id)} />
                </td>
            )}
            {columnas.map((k, j) => (
                <td
                    key={k.titulo}
                    className={cn(
                        td,
                        fondo,
                        k.visible,
                        k.extra,
                        // El borde azul de la fila elegida va en la primera celda (la casilla, si la hay).
                        j === 0 && marcado === undefined && elegida && 'shadow-[inset_3px_0_0_#1E3A7B]',
                        // Con el foco del teclado en la fila, el mismo borde azul.
                        j === 0 && marcado === undefined && 'group-focus-visible:shadow-[inset_3px_0_0_#1E3A7B]',
                    )}
                >
                    {k.celda(e, indice, elegida, buscadas)}
                </td>
            ))}
        </tr>
    );
});

export function Vacio({ titulo, texto, onQuitar }: { titulo: string; texto?: string; onQuitar?: () => void }) {
    return (
        <div className="flex flex-col items-center justify-center gap-2 px-6 py-12 text-center">
            <p className="text-[15px] font-semibold">{titulo}</p>
            {texto && <p className="text-sm text-[#56627F]">{texto}</p>}
            {onQuitar && (
                <button
                    type="button"
                    onClick={onQuitar}
                    className="mt-2 h-9 cursor-pointer rounded-[12px] border-[1.5px] border-[#D3DDF3] px-4 text-sm font-medium text-[#1E3A7B] hover:border-[#1E3A7B]"
                >
                    Quitar filtros
                </button>
            )}
        </div>
    );
}
