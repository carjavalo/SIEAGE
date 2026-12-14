import { AlertaEdadGrado } from '@/components/estudiantes/alerta-edad';
import { EstadoMatricula, puedeDeshabilitar } from '@/components/estudiantes/deshabilitar';
import { DocumentosEstudiante } from '@/components/estudiantes/documentos';
import { AgregarAcudiente, EditarAcudiente, EditarEstudiante } from '@/components/estudiantes/editar-datos';
import { EditarModalidad } from '@/components/estudiantes/editar-modalidad';
import { Marca, PuntoSede, iniciales, sedeInfo, textoSituacion } from '@/components/estudiantes/etiquetas';
import { OrigenPromocion, PromocionEstudiante, puedePromover } from '@/components/estudiantes/promocion';
import { CambiarGrupo } from '@/components/estudiantes/cambiar-grupo';
import { Bloque, ContenidoFicha, PanelFicha, Sep, TarjetaContacto } from '@/components/ficha';
import { DevolverAInscritos } from '@/components/inscritos/devolver';
import { type FichaDetalle, type Grado, edad, fecha, llevaTecnica, oPorAsignar, parentescoDe } from '@/lib/estudiantes';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { CircleAlert, FileText, NotebookPen, StickyNote } from 'lucide-react';
import { type RefObject } from 'react';

type Props = {
    ficha: FichaDetalle | null;
    abierta: boolean;
    /** Se está trayendo la ficha de otro estudiante: la actual se atenúa. */
    cargando: boolean;
    posicion: number;
    total: number;
    panel: RefObject<HTMLElement | null>;
    onCerrar: () => void;
    onMover: (paso: 1 | -1) => void;
    /**
     * Año que se está viendo, si se trabaja en él: el año en curso (desde él se promueve) o el
     * planeado que le sigue (después de promover). En los dos se deshabilita, se cambia de grupo y
     * se corrige la promoción. null en un año cerrado: la ficha solo se consulta.
     */
    anioAbierto?: { anio: number; planeado: boolean } | null;
    grados?: Grado[];
};

/** Ficha del estudiante elegido, al lado de la lista. */
export function FichaEstudiante({ ficha, abierta, panel, ...resto }: Props) {
    return (
        <PanelFicha abierta={abierta} panel={panel} etiqueta="Ficha del estudiante">
            {ficha && <Contenido key={ficha.estudiante.id} ficha={ficha} {...resto} />}
        </PanelFicha>
    );
}

function Contenido({ ficha, ...resto }: Omit<Props, 'ficha' | 'abierta' | 'panel'> & { ficha: FichaDetalle }) {
    const { anioAbierto, grados = [], ...demas } = resto;
    const { estudiante: e, actual: m, historia, acudientes } = ficha;
    const { auth } = usePage<SharedData>().props;
    // Su matrícula es la del año que se ve y en ese año se trabaja (en curso o planeado).
    const abierto = !!m && anioAbierto?.anio === m.anio;
    const planeado = abierto && !!anioAbierto?.planeado;
    // Desde el año en curso (no el planeado) se promueve al siguiente.
    const enCurso = abierto && !planeado;
    // Los datos de la persona no son de un año: se corrigen desde cualquiera.
    const editable = auth.puedeEditarDatos;
    const anios = edad(e.fecha_nacimiento);
    const retirado = m && m.estado !== 'activo';
    // La sede solo se repite en la historia si el estudiante ha pasado por más de una.
    const variasSedes = new Set(historia.map((h) => h.sede_codigo)).size > 1;

    return (
        <ContenidoFicha
            {...demas}
            iniciales={iniciales(e.nombre_completo)}
            titulo={e.nombre_completo}
            detalle={
                <>
                    {e.tipo_documento} {e.numero_documento}
                    {anios !== null && ` · ${anios} años`}
                </>
            }
            marcas={
                m && (
                    <>
                        <span className="font-semibold text-[#1E3A7B] tabular-nums">
                            {m.grupo ?? m.grado} · {m.anio}
                        </span>
                        <Marca valor={m.condicion} />
                        <Marca valor={m.estado} />
                    </>
                )
            }
            accion={{ href: `/estudiantes/${e.id}${m ? `?anio=${m.anio}` : ''}`, texto: 'Ficha completa e impresión', icono: FileText }}
            acciones={editable && <EditarEstudiante estudiante={e} />}
        >
            {ficha.edad && m && <AlertaEdadGrado alerta={ficha.edad} grado={m.grado} className="mx-5 mt-3.5" />}

            {retirado && (m.fecha_retiro || m.motivo_retiro) && (
                <div className="mx-5 mt-3.5 flex items-start gap-3 rounded-[16px] bg-[#FDECEC] px-4 py-3 text-[14px] text-[#8E2323]">
                    <CircleAlert className="mt-0.5 size-[18px] shrink-0" />
                    <p>
                        <b className="font-semibold">
                            {textoSituacion(m.estado)}
                            {m.fecha_retiro && ` el ${fecha(m.fecha_retiro)}`}
                        </b>
                        {m.motivo_retiro && (
                            <>
                                <br />
                                <span className="text-[#A12B2B]">{m.motivo_retiro}</span>
                            </>
                        )}
                    </p>
                </div>
            )}

            <div>
                <Bloque
                    titulo={acudientes.length > 1 ? `Acudientes · ${acudientes.length}` : 'Acudiente'}
                    accion={editable && <AgregarAcudiente estudianteId={e.id} parentescos={ficha.parentescos} primero={acudientes.length === 0} />}
                >
                    {acudientes.length === 0 ? (
                        <p className="text-sm text-[#56627F]">Sin acudiente registrado</p>
                    ) : (
                        <div className="space-y-2">
                            {[...acudientes]
                                .sort((a, b) => b.es_principal - a.es_principal)
                                .map((a) => (
                                    <TarjetaContacto
                                        key={a.id}
                                        nombre={a.nombre}
                                        detalle={`${parentescoDe(a)} · ${a.tipo_documento} ${a.numero_documento}`}
                                        insignia={a.es_principal ? 'Principal' : undefined}
                                        celular={a.telefono_celular}
                                        fijo={a.telefono_fijo}
                                        correo={a.email}
                                        direccion={[a.direccion, a.barrio].filter(Boolean).join(' · ') || null}
                                        accion={
                                            editable && (
                                                <EditarAcudiente
                                                    estudianteId={e.id}
                                                    acudiente={a}
                                                    total={acudientes.length}
                                                    parentescos={ficha.parentescos}
                                                />
                                            )
                                        }
                                    />
                                ))}
                        </div>
                    )}
                </Bloque>

                {m && (
                    <Bloque titulo={`Matrícula ${m.anio}`}>
                        <p className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[14px] text-[#16223F]">
                            <span>{m.grado}</span>
                            <Sep />
                            <b className="font-semibold">{oPorAsignar(m.grupo, m.por_asignar?.grupo) ?? '—'}</b>
                            <Sep />
                            <span className="inline-flex items-center gap-1.5">
                                <PuntoSede codigo={m.sede_codigo} />
                                {m.sede}
                            </span>
                            {oPorAsignar(m.jornada, m.por_asignar?.jornada) && (
                                <>
                                    <Sep />
                                    <span>{m.jornada ?? 'Jornada por asignar'}</span>
                                </>
                            )}
                            {(m.modalidad || (llevaTecnica(m) && m.por_asignar?.tecnica)) && (
                                <>
                                    <Sep />
                                    <span>{m.modalidad ? `Técnica: ${m.modalidad}` : 'Técnica por asignar'}</span>
                                </>
                            )}
                        </p>
                        <p className="mt-1 text-[14px] text-[#56627F]">
                            Matriculado el {fecha(m.fecha_matricula) ?? '—'} <Sep /> Nació el {fecha(e.fecha_nacimiento) ?? '—'}
                        </p>
                        {/* La técnica es de 10.º y 11.º (no de los ciclos); si ya tenía una (dato viejo), se puede corregir igual. */}
                        {editable && (llevaTecnica(m) || m.modalidad) && (
                            <div className="mt-2">
                                <EditarModalidad estudianteId={e.id} matriculaId={m.id} modalidad={m.modalidad} opciones={ficha.modalidades ?? []} />
                            </div>
                        )}
                        {ficha.boletin && (
                            <Link
                                href={`/boletines?ver=${e.id}`}
                                className="mt-2 inline-flex items-center gap-1.5 text-[14px] font-semibold text-[#1E3A7B] underline-offset-4 hover:underline"
                            >
                                <NotebookPen className="size-4" />
                                Boletín de transición
                            </Link>
                        )}
                    </Bloque>
                )}

                {ficha.documentos && (
                    <Bloque titulo="Documentos de matrícula">
                        <DocumentosEstudiante estudianteId={e.id} matriculaId={m?.id} documentos={ficha.documentos} editable={editable} />
                    </Bloque>
                )}

                {m && abierto && (puedeDeshabilitar(auth) || ficha.novedades.length > 0 || ficha.inscripcion) && (
                    <Bloque titulo={`Estado en ${m.anio}`}>
                        <EstadoMatricula
                            estudianteId={e.id}
                            nombre={e.nombre_completo}
                            estado={m.estado}
                            novedades={ficha.novedades}
                            anio={m.anio}
                            planeado={planeado}
                        />
                        {ficha.inscripcion && <DevolverAInscritos solicitudId={ficha.inscripcion} nombre={e.nombre_completo} className="mt-2" />}
                    </Bloque>
                )}

                {m && abierto && m.estado === 'activo' && editable && ficha.sedes && ficha.sedes.length > 0 && (
                    <Bloque titulo="Cambiar de grupo, grado o sede">
                        <CambiarGrupo
                            estudianteId={e.id}
                            nombre={e.nombre_completo}
                            grupoActual={m.grupo ?? `${m.grado} sin grupo`}
                            sinGrupo={!m.grupo}
                            sedeActual={m.sede}
                            grupos={ficha.sedes.flatMap((s) => s.grupos.map((g) => ({ ...g, sede: s.codigo, sede_id: s.id })))}
                            gradoActual={m.grado_id}
                            gradoNombre={m.grado}
                            anio={m.anio}
                        />
                    </Bloque>
                )}

                {/* Viendo el año planeado: de dónde llegó al promover; ahí se deshace o se marca que reprobó. */}
                {m && planeado && ficha.origen && (
                    <Bloque titulo={`Viene de ${ficha.origen.anio}`}>
                        <OrigenPromocion
                            anio={m.anio}
                            estudianteId={e.id}
                            nombre={e.nombre_completo}
                            origen={ficha.origen}
                            activo={m.estado === 'activo'}
                        />
                    </Bloque>
                )}

                {m && (ficha.promocion || (enCurso && m.estado === 'activo' && puedePromover(auth))) && (
                    <Bloque titulo={`Año ${m.anio + 1}`}>
                        <PromocionEstudiante
                            anio={m.anio}
                            estudianteId={e.id}
                            nombre={e.nombre_completo}
                            grado={m.grado}
                            reprobado={m.resultado === 'reprobado'}
                            activo={enCurso && m.estado === 'activo'}
                            siguiente={grados.find((g) => g.numero === m.grado_numero + 1)}
                            promocion={ficha.promocion}
                        />
                    </Bloque>
                )}

                {historia.length > 0 && (
                    <Bloque titulo="Historia en la institución">
                        {!variasSedes && (
                            <p className="-mt-1 mb-2.5 flex items-center gap-1.5 text-[13px] text-[#56627F]">
                                <PuntoSede codigo={historia[0].sede_codigo} />
                                Siempre en la sede {historia[0].sede}
                            </p>
                        )}
                        <ol className="relative">
                            {historia.map((h, i) => {
                                const ultimo = i === historia.length - 1;
                                const notas = [
                                    h.condicion === 'repitente' && (
                                        <span key="r" className="text-[#8A5A0B]">
                                            repitió
                                        </span>
                                    ),
                                    h.estado !== 'activo' && (
                                        <span key="e" className="text-[#A12B2B]">
                                            {textoSituacion(h.estado).toLowerCase()}
                                        </span>
                                    ),
                                ].filter(Boolean);
                                return (
                                    <li key={h.id} className={cn('relative flex gap-3.5', !ultimo && 'pb-2.5')}>
                                        {!ultimo && (
                                            <span aria-hidden className="absolute top-[18px] bottom-0.5 left-1 w-0.5 rounded-full bg-[#DCE5F8]" />
                                        )}
                                        <span
                                            aria-hidden
                                            className={cn(
                                                'relative mt-[5px] size-2.5 shrink-0 rounded-full',
                                                i === 0 ? 'bg-[#1E3A7B]' : 'bg-white ring-2 ring-[#B7C6EA] ring-inset',
                                            )}
                                        />
                                        <div className="flex min-w-0 flex-1 items-baseline gap-3 text-[14px]">
                                            <span
                                                className={cn(
                                                    'w-10 shrink-0 font-semibold tabular-nums',
                                                    i === 0 ? 'text-[#1E3A7B]' : 'text-[#16223F]',
                                                )}
                                            >
                                                {h.anio}
                                            </span>
                                            <span className="min-w-0 flex-1 truncate text-[#3E4A68]">
                                                {h.grado} · <b className="font-semibold text-[#16223F]">{h.grupo ?? '—'}</b>
                                                {notas.map((n, k) => (
                                                    <span key={k}> · {n}</span>
                                                ))}
                                            </span>
                                            {variasSedes && (
                                                <span className="flex shrink-0 items-center gap-1.5 text-[13px] text-[#56627F]" title={h.sede}>
                                                    <PuntoSede codigo={h.sede_codigo} />
                                                    {sedeInfo(h.sede_codigo).corto}
                                                </span>
                                            )}
                                        </div>
                                    </li>
                                );
                            })}
                        </ol>
                    </Bloque>
                )}

                {m?.observaciones && (
                    <Bloque titulo="Observaciones">
                        <p className="flex items-start gap-2.5 rounded-[16px] bg-[#FFF7E8] px-4 py-3 text-[14px] leading-relaxed text-[#6B4A0E]">
                            <StickyNote className="mt-0.5 size-4 shrink-0 text-[#B7862C]" />
                            <span className="whitespace-pre-line">{m.observaciones}</span>
                        </p>
                    </Bloque>
                )}
            </div>
        </ContenidoFicha>
    );
}
