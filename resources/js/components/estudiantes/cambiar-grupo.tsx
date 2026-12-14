import { dialogo } from '@/components/estudiantes/deshabilitar';
import { botonSecundario } from '@/components/formulario';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { LoaderCircle, TrendingUp } from 'lucide-react';
import { useState } from 'react';
import { sileo } from 'sileo';

export function CambiarGrupo({
    estudianteId,
    nombre,
    grupoActual,
    sinGrupo = false,
    sedeActual,
    grupos,
    gradoActual,
    gradoNombre,
    anio,
    className,
}: {
    estudianteId: number;
    nombre: string;
    grupoActual: string;
    /** Aún no tiene grupo (6.º recién promovido): se le asigna uno y toma su jornada. */
    sinGrupo?: boolean;
    sedeActual: string;
    grupos: Array<{
        id: number;
        codigo: string;
        sede: string;
        sede_id: number;
        grado_id: number;
        grado: string;
        grado_numero: number;
        jornada?: string | null;
        ciclo: boolean;
    }>;
    gradoActual: number;
    gradoNombre?: string;
    anio?: number;
    className?: string;
}) {
    const [abierto, setAbierto] = useState(false);
    const [enviando, setEnviando] = useState(false);
    const [sedeId, setSedeId] = useState('');
    const [grupoId, setGrupoId] = useState('');
    const [razon, setRazon] = useState('');

    const sedes = Array.from(new Set(grupos.map((g) => g.sede_id))).map((id) => {
        const g = grupos.find((x) => x.sede_id === id);
        return { id, nombre: g?.sede };
    });

    // Todos los grupos de la sede elegida (de cualquier grado), agrupados por grado; los
    // ciclos de la jornada sabatina van aparte, al final, en orden (Ciclo I… Ciclo VI).
    const gruposDeLaSede = grupos
        .filter((g) => (sedeId ? g.sede_id.toString() === sedeId : true))
        .sort((a, b) => a.grado_numero - b.grado_numero || a.codigo.localeCompare(b.codigo));
    const regulares = gruposDeLaSede.filter((g) => !g.ciclo);
    const ciclos = gruposDeLaSede.filter((g) => g.ciclo);
    const gradosDeLaSede = Array.from(new Set(regulares.map((g) => g.grado_id)))
        .map((id) => {
            const g = regulares.find((x) => x.grado_id === id)!;
            return { id, nombre: g.grado, numero: g.grado_numero, grupos: regulares.filter((x) => x.grado_id === id) };
        })
        // Su propio grado primero: es lo que casi siempre se elige.
        .sort((a, b) => Number(b.id === gradoActual) - Number(a.id === gradoActual));
    const hayCiclos = grupos.some((g) => g.ciclo);
    // Si ya está en un ciclo, su grado no es «el grado actual» de la lista de grupos.
    const enCiclo = grupos.some((g) => g.ciclo && g.codigo === grupoActual);
    // Sin grupo y sin grupos de su grado ese año: primero hay que crearlos en Sedes (si no, se elegiría otro grado).
    const faltanGruposDelGrado = sinGrupo && !grupos.some((g) => !g.ciclo && g.grado_id === gradoActual);
    // Cada grupo con su jornada: el estudiante toma la del grupo.
    const etiqueta = (g: (typeof grupos)[number]) => `${g.codigo}${g.jornada && !g.ciclo ? ` · ${g.jornada}` : ''} (${g.sede})`;

    const cambiar = () => {
        if (!grupoId || !razon.trim()) return;

        router.post(
            `/estudiantes/${estudianteId}/cambiar-grupo`,
            { grupo_id: grupoId, razon },
            {
                onStart: () => setEnviando(true),
                onFinish: () => setEnviando(false),
                onSuccess: () => {
                    setAbierto(false);
                    setSedeId('');
                    setGrupoId('');
                    setRazon('');
                    sileo.success({ title: 'Cambio registrado', description: `${nombre} cambió de grupo, grado y/o sede.` });
                },
                onError: (errores) => sileo.error({ title: 'Error al cambiar', description: Object.values(errores)[0] as string }),
            },
        );
    };

    return (
        <>
            <button
                type="button"
                onClick={() => setAbierto(true)}
                className={cn(
                    'flex h-10 w-full cursor-pointer items-center justify-center gap-2 rounded-[12px] border-[1.5px] border-[#D3DDF3] bg-white px-4 text-[14px] font-semibold text-[#3E4A68] transition hover:bg-[#F5F7FC]',
                    className,
                )}
            >
                <TrendingUp className="size-4" />
                {sinGrupo ? 'Asignar grupo y jornada' : 'Cambiar de grupo, grado o sede'}
            </button>

            <Dialog open={abierto} onOpenChange={(v) => !enviando && setAbierto(v)}>
                <DialogContent className={dialogo}>
                    <DialogHeader>
                        <DialogTitle className="text-xl font-semibold">
                            {sinGrupo ? 'Asignar grupo y jornada' : `Cambiar de grupo, ${hayCiclos ? 'ciclo, ' : ''}grado o sede`}
                        </DialogTitle>
                        <DialogDescription className="text-[#56627F]">
                            {sinGrupo ? (
                                <>
                                    {nombre} aún no tiene grupo ({sedeActual}). Elige su grupo: la jornada es la del grupo.
                                </>
                            ) : (
                                <>
                                    {nombre} está en <b className="font-semibold text-[#16223F]">{grupoActual}</b> ({sedeActual}). Elige el nuevo{' '}
                                    {hayCiclos ? 'grupo o ciclo' : 'grupo'}, que puede ser de otro grado o sede.
                                </>
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    {faltanGruposDelGrado && (
                        <p className="rounded-[12px] bg-[#FFF6E5] px-3 py-2 text-[13.5px] leading-snug text-[#7A4B00]">
                            Aún no hay grupos de {gradoNombre ?? 'su grado'}
                            {anio ? ` en ${anio}` : ''}: créalos primero en Sedes, con su jornada y cupo.
                        </p>
                    )}
                    <div className="space-y-4">
                        <div>
                            <label className="block text-sm font-semibold text-[#16223F] mb-2">Sede</label>
                            <select
                                value={sedeId}
                                onChange={(e) => {
                                    setSedeId(e.target.value);
                                    setGrupoId('');
                                }}
                                disabled={enviando}
                                className="w-full px-4 py-2 border border-[#D3DDF3] rounded-lg text-[14px] focus:outline-none focus:ring-2 focus:ring-[#1E3A7B]"
                            >
                                <option value="">Todas las sedes</option>
                                {sedes.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.nombre}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="block text-sm font-semibold text-[#16223F] mb-2">Nuevo grupo</label>
                            <select
                                value={grupoId}
                                onChange={(e) => setGrupoId(e.target.value)}
                                disabled={enviando || gruposDeLaSede.length === 0}
                                className="w-full px-4 py-2 border border-[#D3DDF3] rounded-lg text-[14px] focus:outline-none focus:ring-2 focus:ring-[#1E3A7B]"
                            >
                                <option value="">{hayCiclos ? 'Elige un grupo o ciclo...' : 'Elige un grupo...'}</option>
                                {gradosDeLaSede.map((gr) => (
                                    <optgroup key={gr.id} label={gr.nombre + (gr.id === gradoActual && !enCiclo ? ' (grado actual)' : '')}>
                                        {gr.grupos.map((g) => (
                                            <option key={g.id} value={g.id}>
                                                {etiqueta(g)}
                                            </option>
                                        ))}
                                    </optgroup>
                                ))}
                                {ciclos.length > 0 && (
                                    <optgroup label="Jornada sabatina (ciclos)">
                                        {ciclos.map((g) => (
                                            <option key={g.id} value={g.id}>
                                                {etiqueta(g)}
                                            </option>
                                        ))}
                                    </optgroup>
                                )}
                            </select>
                            {gruposDeLaSede.length === 0 && sedeId && (
                                <p className="text-xs text-[#A12B2B] mt-1">No hay grupos disponibles en esta sede</p>
                            )}
                        </div>
                        <div>
                            <label className="block text-sm font-semibold text-[#16223F] mb-2">Razón del cambio</label>
                            <textarea
                                value={razon}
                                onChange={(e) => setRazon(e.target.value)}
                                disabled={enviando}
                                placeholder="Explica por qué cambia de grupo, grado o sede..."
                                minLength={10}
                                maxLength={300}
                                rows={3}
                                className="w-full px-4 py-2 border border-[#D3DDF3] rounded-lg text-[14px] focus:outline-none focus:ring-2 focus:ring-[#1E3A7B]"
                            />
                            <p className="text-xs text-[#8C97B3] mt-1">{razon.length}/300</p>
                        </div>
                    </div>
                    <div className="flex justify-end gap-2">
                        <button type="button" onClick={() => setAbierto(false)} disabled={enviando} className={botonSecundario}>
                            Cancelar
                        </button>
                        <button
                            type="button"
                            onClick={cambiar}
                            disabled={enviando || !grupoId || razon.length < 10}
                            className="flex h-11 cursor-pointer items-center justify-center gap-2 rounded-[13px] bg-[#1E3A7B] px-5 text-[15px] font-semibold text-white transition hover:bg-[#172E63] disabled:cursor-default disabled:opacity-50"
                        >
                            {enviando && <LoaderCircle className="size-4 animate-spin" />}
                            Cambiar
                        </button>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}


