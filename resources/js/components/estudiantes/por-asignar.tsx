import { panelDesplegable, useAlPulsarFuera } from '@/components/desplegable';
import { type GradoPorAsignar, numero } from '@/lib/estudiantes';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { ChevronDown, ChevronRight } from 'lucide-react';
import { type KeyboardEvent, useId, useRef, useState } from 'react';

/** «126 sin grupo · 98 sin técnica» (lo que haya). */
const queFalta = (g: GradoPorAsignar) =>
    [g.sin_grupo > 0 && `${numero(g.sin_grupo)} sin grupo`, g.sin_tecnica > 0 && `${numero(g.sin_tecnica)} sin técnica`].filter(Boolean).join(' · ');

/**
 * «228 por asignar»: a cuántos activos les falta grupo o técnica en los años abiertos y en qué
 * grado están, se esté viendo el que se esté viendo. Cada grado abre su lista ya filtrada con ellos.
 */
export function PorAsignar({ grados, sede }: { grados: GradoPorAsignar[]; sede: string | null }) {
    const [abierto, setAbierto] = useState(false);
    const contenedor = useRef<HTMLDivElement>(null);
    const boton = useRef<HTMLButtonElement>(null);
    const id = useId();
    const total = grados.reduce((t, g) => t + g.sin_grupo + g.sin_tecnica, 0);

    const cerrar = () => setAbierto(false);
    useAlPulsarFuera(contenedor, abierto, cerrar);

    if (total === 0) return null;

    const alTeclear = (e: KeyboardEvent) => {
        if (e.key !== 'Escape' || !abierto) return;
        e.stopPropagation();
        cerrar();
        boton.current?.focus();
    };

    return (
        <div ref={contenedor} className="relative" onKeyDown={alTeclear}>
            <button
                ref={boton}
                type="button"
                aria-expanded={abierto}
                aria-controls={`${id}-grados`}
                onClick={() => setAbierto((a) => !a)}
                className="focus-visible:outline-foco relative flex h-[22px] cursor-pointer items-center gap-1 rounded-full bg-[#FFF6E5] pr-1.5 pl-2.5 text-[13px] font-semibold whitespace-nowrap text-[#7A4B00] ring-1 ring-[#F0D9A8] transition after:absolute after:-inset-1.5 hover:bg-[#FFEFD0] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-solid aria-expanded:bg-[#FFEFD0]"
            >
                <span className="tabular-nums">{numero(total)}</span> por asignar
                <ChevronDown aria-hidden className={cn('size-3.5 transition-transform duration-200', abierto && 'rotate-180')} />
            </button>

            {abierto && (
                <div id={`${id}-grados`} className={cn(panelDesplegable, 'left-0 w-[290px] max-w-[calc(100vw-2rem)]')}>
                    <p className="px-3 pt-2 pb-1.5 text-[12.5px] leading-snug text-[#56627F]">
                        Estudiantes activos que aún no tienen grupo o técnica. Elige un grado para verlos.
                    </p>
                    <ul>
                        {grados.map((g) => (
                            <li key={`${g.anio}-${g.grado_id}`}>
                                <Link
                                    href="/estudiantes"
                                    data={{ anio: g.anio, grado: g.grado_id, por_asignar: 1, ...(sede ? { sede } : {}) }}
                                    className="group flex items-center gap-3 rounded-[12px] px-3 py-2 text-[#16223F] transition-colors outline-none hover:bg-[#EEF2FB] focus-visible:bg-[#EEF2FB]"
                                >
                                    <span className="min-w-0 flex-1">
                                        <span className="block text-[15px] font-medium group-hover:text-[#1E3A7B]">
                                            {g.grado} <span className="font-normal text-[#56627F] tabular-nums">{g.anio}</span>
                                        </span>
                                        <span className="block text-[13px] text-[#7A4B00] tabular-nums">{queFalta(g)}</span>
                                    </span>
                                    <ChevronRight aria-hidden className="size-[18px] shrink-0 text-[#8792AB] group-hover:text-[#1E3A7B]" />
                                </Link>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
