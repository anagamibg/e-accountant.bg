import { ChevronDown } from 'lucide-react';
import { useState } from 'react';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

const QUESTIONS = ['1', '2', '3', '4', '5', '6'];

/** The usual questions, one open at a time. */
export function FaqList() {
    const { t } = useTrans();
    const [open, setOpen] = useState<string | null>('1');

    return (
        <div className="divide-border border-border bg-card divide-y rounded-xl border">
            {QUESTIONS.map((key) => {
                const isOpen = open === key;

                return (
                    <div key={key}>
                        <h3>
                            <button
                                type="button"
                                aria-expanded={isOpen}
                                aria-controls={`faq-${key}`}
                                onClick={() => setOpen(isOpen ? null : key)}
                                className="flex w-full items-center gap-4 px-5 py-4 text-left"
                            >
                                <span className="flex-1 text-sm font-medium sm:text-base">
                                    {t(`home.faq.q${key}`)}
                                </span>
                                <ChevronDown
                                    className={cn(
                                        'text-muted-foreground size-4 shrink-0 transition-transform duration-200',
                                        isOpen && 'rotate-180',
                                    )}
                                />
                            </button>
                        </h3>
                        <div
                            id={`faq-${key}`}
                            hidden={!isOpen}
                            className="text-muted-foreground px-5 pb-5 text-sm text-pretty"
                        >
                            {t(`home.faq.a${key}`)}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}
