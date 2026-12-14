import { dialogo } from '@/components/estudiantes/deshabilitar';
import { botonSecundario } from '@/components/formulario';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { router } from '@inertiajs/react';
import { LoaderCircle, Pencil } from 'lucide-react';
import { useState } from 'react';
import { sileo } from 'sileo';

/**
 * Asignar o corregir la técnica (modalidad de la media) de la matrícula, desde la ficha: se
 * elige de las que ya existen. Escribirla a mano creaba modalidades repetidas
 * («Asistencia Administrativa» además de «Asist. Admin.»).
 */
export function EditarModalidad({
    estudianteId,
    matriculaId,
    modalidad,
    opciones,
    className,
}: {
    estudianteId: number;
    matriculaId: number;
    modalidad: string | null;
    opciones: { id: number; nombre: string }[];
    className?: string;
}) {
    const [abierto, setAbierto] = useState(false);
    const [enviando, setEnviando] = useState(false);
    const actual = () => String(opciones.find((o) => o.nombre === modalidad)?.id ?? '');
    const [valor, setValor] = useState(actual);

    const guardar = () => {
        router.put(
            `/estudiantes/${estudianteId}/modalidad`,
            { matricula_id: matriculaId, modalidad_id: valor === '' ? null : Number(valor) },
            {
                preserveScroll: true,
                onStart: () => setEnviando(true),
                onFinish: () => setEnviando(false),
                onSuccess: () => {
                    setAbierto(false);
                    sileo.success({ title: valor === '' ? 'Se quitó la técnica' : 'Técnica guardada' });
                },
                onError: (errores) => sileo.error({ title: 'No se pudo guardar', description: Object.values(errores)[0] as string }),
            },
        );
    };

    return (
        <>
            <button
                type="button"
                onClick={() => {
                    setValor(actual());
                    setAbierto(true);
                }}
                className={
                    className ?? 'inline-flex items-center gap-1.5 text-[13px] font-semibold text-[#1E3A7B] underline-offset-4 hover:underline'
                }
            >
                <Pencil className="size-3.5" />
                {modalidad ? 'Cambiar técnica' : 'Asignar técnica'}
            </button>

            <Dialog open={abierto} onOpenChange={(v) => !enviando && setAbierto(v)}>
                <DialogContent className={dialogo}>
                    <DialogHeader>
                        <DialogTitle className="text-xl font-semibold">Técnica</DialogTitle>
                        <DialogDescription className="text-[#56627F]">
                            Elige la técnica (modalidad de la media) de esta matrícula, o «Sin técnica» para quitarla.
                        </DialogDescription>
                    </DialogHeader>
                    <select
                        value={valor}
                        onChange={(e) => setValor(e.target.value)}
                        disabled={enviando}
                        aria-label="Técnica"
                        className="w-full rounded-lg border border-[#D3DDF3] bg-white px-4 py-2 text-[14px] focus:ring-2 focus:ring-[#1E3A7B] focus:outline-none"
                    >
                        <option value="">Sin técnica</option>
                        {opciones.map((o) => (
                            <option key={o.id} value={o.id}>
                                {o.nombre}
                            </option>
                        ))}
                    </select>
                    <div className="flex justify-end gap-2">
                        <button type="button" onClick={() => setAbierto(false)} disabled={enviando} className={botonSecundario}>
                            Cancelar
                        </button>
                        <button
                            type="button"
                            onClick={guardar}
                            disabled={enviando}
                            className="flex h-11 cursor-pointer items-center justify-center gap-2 rounded-[13px] bg-[#1E3A7B] px-5 text-[15px] font-semibold text-white transition hover:bg-[#172E63] disabled:opacity-50"
                        >
                            {enviando && <LoaderCircle className="size-4 animate-spin" />}
                            Guardar
                        </button>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}
