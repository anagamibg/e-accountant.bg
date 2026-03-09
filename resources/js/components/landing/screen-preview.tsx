import { useTrans } from '@/lib/i18n';

export type ScreenKind =
    | 'figures'
    | 'trial'
    | 'ledger'
    | 'partners'
    | 'reports'
    | 'documents';

/**
 * A small, honest picture of each screen.
 *
 * Six different drawings rather than six of the same card with a different
 * icon: what the trial balance looks like is the argument for the trial
 * balance, and a coloured square next to a paragraph is not.
 *
 * Everything is drawn from the portal's own tokens, so the previews follow
 * light and dark without a second set of assets.
 */
export function ScreenPreview({ kind }: { kind: ScreenKind }) {
    const { t } = useTrans();

    return (
        <svg
            viewBox="0 0 420 210"
            role="img"
            aria-label={t(`home.features.${kind}`)}
            className="h-auto w-full font-sans"
        >
            <rect width="420" height="210" rx="10" fill="var(--card)" />
            {kind === 'figures' && <Figures />}
            {kind === 'trial' && <Trial />}
            {kind === 'ledger' && <Ledger />}
            {kind === 'partners' && <Partners />}
            {kind === 'reports' && <Reports />}
            {kind === 'documents' && <Documents />}
        </svg>
    );
}

const TINTS = [
    'var(--chart-3)',
    'var(--chart-5)',
    'var(--chart-1)',
    'var(--chart-6)',
];

function Figures() {
    const cards = [
        { x: 20, v: '28 348,54 €', d: '+16,8%' },
        { x: 148, v: '11 826,26 €', d: '−4,1%' },
        { x: 276, v: '16 522,28 €', d: '+30,7%' },
    ];

    return (
        <>
            {cards.map((card, index) => (
                <g key={card.x}>
                    <rect
                        x={card.x}
                        y="20"
                        width="124"
                        height="74"
                        rx="9"
                        fill="var(--background)"
                        stroke="var(--border)"
                    />
                    <rect
                        x={card.x + 12}
                        y="32"
                        width="20"
                        height="20"
                        rx="6"
                        fill={TINTS[index]}
                        opacity="0.16"
                    />
                    <circle
                        cx={card.x + 22}
                        cy="42"
                        r="4"
                        fill={TINTS[index]}
                    />
                    <rect
                        x={card.x + 38}
                        y="38"
                        width="52"
                        height="6"
                        rx="3"
                        fill="var(--muted-foreground)"
                        opacity="0.55"
                    />
                    <text
                        x={card.x + 12}
                        y="72"
                        fontSize="14"
                        fontWeight="600"
                        fill="var(--foreground)"
                    >
                        {card.v}
                    </text>
                    <text
                        x={card.x + 12}
                        y="86"
                        fontSize="7"
                        fill="var(--positive)"
                    >
                        {card.d}
                    </text>
                </g>
            ))}

            <rect
                x="20"
                y="106"
                width="380"
                height="86"
                rx="9"
                fill="var(--background)"
                stroke="var(--border)"
            />
            {[124, 148, 172].map((y) => (
                <line
                    key={y}
                    x1="34"
                    y1={y}
                    x2="386"
                    y2={y}
                    stroke="var(--border)"
                    strokeDasharray="3 5"
                />
            ))}
            {[26, 40, 33, 48, 38, 56, 45, 62, 50, 68].map((height, index) => {
                const x = 38 + index * 35;

                return (
                    <g key={x}>
                        <rect
                            x={x}
                            y={178 - height}
                            width="9"
                            height={height}
                            rx="2.5"
                            fill="var(--chart-1)"
                        />
                        <rect
                            x={x + 11}
                            y={178 - height * 0.6}
                            width="9"
                            height={height * 0.6}
                            rx="2.5"
                            fill="var(--chart-4)"
                        />
                    </g>
                );
            })}
            <line x1="34" y1="178" x2="386" y2="178" stroke="var(--border)" />
        </>
    );
}

function Trial() {
    const rows = [
        {
            code: '401',
            name: 'Доставчици',
            a: '1 611,94',
            b: '1 644,36',
            depth: 0,
        },
        {
            code: '401/1',
            name: 'Аналитично',
            a: '842,10',
            b: '860,00',
            depth: 1,
        },
        {
            code: '411',
            name: 'Клиенти',
            a: '41 055,00',
            b: '39 330,00',
            depth: 0,
        },
        {
            code: '503',
            name: 'Разплащателна сметка',
            a: '6 162,52',
            b: '—',
            depth: 0,
        },
        {
            code: '601',
            name: 'Разходи за материали',
            a: '2 480,00',
            b: '—',
            depth: 0,
        },
    ];

    return (
        <>
            <rect
                x="20"
                y="18"
                width="130"
                height="18"
                rx="6"
                fill="var(--muted)"
            />
            <rect
                x="28"
                y="24"
                width="60"
                height="6"
                rx="3"
                fill="var(--muted-foreground)"
                opacity="0.5"
            />
            <rect
                x="300"
                y="18"
                width="100"
                height="18"
                rx="6"
                fill="var(--muted)"
            />

            <line x1="20" y1="50" x2="400" y2="50" stroke="var(--border)" />
            <text x="20" y="46" fontSize="7" fill="var(--muted-foreground)">
                Код
            </text>
            <text x="86" y="46" fontSize="7" fill="var(--muted-foreground)">
                Сметка
            </text>
            <text
                x="286"
                y="46"
                fontSize="7"
                textAnchor="end"
                fill="var(--muted-foreground)"
            >
                Дебит
            </text>
            <text
                x="396"
                y="46"
                fontSize="7"
                textAnchor="end"
                fill="var(--muted-foreground)"
            >
                Кредит
            </text>

            {rows.map((row, index) => {
                const y = 50 + index * 29;

                return (
                    <g key={row.code}>
                        {index % 2 === 1 && (
                            <rect
                                x="14"
                                y={y + 4}
                                width="392"
                                height="24"
                                rx="6"
                                fill="var(--muted)"
                                opacity="0.5"
                            />
                        )}
                        <text
                            x={20 + row.depth * 12}
                            y={y + 20}
                            fontSize="9"
                            fontWeight={row.depth ? 400 : 600}
                            fill="var(--foreground)"
                        >
                            {row.code}
                        </text>
                        <text
                            x={86 + row.depth * 12}
                            y={y + 20}
                            fontSize="8.5"
                            fill="var(--muted-foreground)"
                        >
                            {row.name}
                        </text>
                        <text
                            x="286"
                            y={y + 20}
                            fontSize="8.5"
                            textAnchor="end"
                            fill="var(--foreground)"
                        >
                            {row.a}
                        </text>
                        <text
                            x="396"
                            y={y + 20}
                            fontSize="8.5"
                            textAnchor="end"
                            fill="var(--foreground)"
                        >
                            {row.b}
                        </text>
                    </g>
                );
            })}
        </>
    );
}

function Ledger() {
    const rows = [
        { d: '01.06', doc: 'ФКС 4821', acc: '411', sum: '1 240,00' },
        { d: '04.06', doc: 'БИ 118', acc: '503', sum: '820,45' },
        { d: '09.06', doc: 'ФКС 4822', acc: '401', sum: '2 100,00' },
        { d: '17.06', doc: 'МО 58', acc: '601', sum: '365,80' },
        { d: '28.06', doc: 'ББ 299', acc: '421', sum: '4 980,00' },
    ];

    return (
        <>
            <rect
                x="20"
                y="16"
                width="230"
                height="22"
                rx="7"
                fill="var(--background)"
                stroke="var(--border)"
            />
            <circle
                cx="34"
                cy="27"
                r="4.5"
                fill="none"
                stroke="var(--muted-foreground)"
                strokeWidth="1.4"
            />
            <line
                x1="37.5"
                y1="30.5"
                x2="41"
                y2="34"
                stroke="var(--muted-foreground)"
                strokeWidth="1.4"
            />
            <text x="48" y="30" fontSize="8" fill="var(--muted-foreground)">
                Търсене по документ или контрагент
            </text>
            <rect
                x="258"
                y="16"
                width="64"
                height="22"
                rx="7"
                fill="var(--background)"
                stroke="var(--border)"
            />
            <rect
                x="330"
                y="16"
                width="70"
                height="22"
                rx="7"
                fill="var(--primary)"
                opacity="0.12"
            />
            <text
                x="365"
                y="30"
                fontSize="7.5"
                textAnchor="middle"
                fill="var(--primary)"
            >
                54 записа
            </text>

            {rows.map((row, index) => {
                const y = 52 + index * 30;

                return (
                    <g key={row.doc}>
                        <line
                            x1="20"
                            y1={y}
                            x2="400"
                            y2={y}
                            stroke="var(--border)"
                        />
                        <text
                            x="20"
                            y={y + 19}
                            fontSize="8.5"
                            fill="var(--muted-foreground)"
                        >
                            {row.d}
                        </text>
                        <rect
                            x="58"
                            y={y + 8}
                            width="46"
                            height="15"
                            rx="5"
                            fill="var(--muted)"
                        />
                        <text
                            x="81"
                            y={y + 19}
                            fontSize="7.5"
                            textAnchor="middle"
                            fill="var(--foreground)"
                        >
                            {row.doc}
                        </text>
                        <text
                            x="120"
                            y={y + 19}
                            fontSize="8.5"
                            fontWeight="600"
                            fill="var(--foreground)"
                        >
                            {row.acc}
                        </text>
                        <rect
                            x="152"
                            y={y + 12}
                            width={70 + index * 22}
                            height="7"
                            rx="3.5"
                            fill="var(--muted-foreground)"
                            opacity="0.28"
                        />
                        <text
                            x="396"
                            y={y + 19}
                            fontSize="8.5"
                            textAnchor="end"
                            fill="var(--foreground)"
                        >
                            {row.sum}
                        </text>
                    </g>
                );
            })}
        </>
    );
}

function Partners() {
    const rows = [
        { name: 'Пиксадоро ЕООД', v: 41055, w: 0.95 },
        { name: 'Виатрикс АД', v: 28430, w: 0.66 },
        { name: 'Нордика Трейд', v: 19870, w: 0.46 },
        { name: 'Ламбда Студио', v: 12240, w: 0.28 },
    ];

    return (
        <>
            <text
                x="20"
                y="32"
                fontSize="10"
                fontWeight="600"
                fill="var(--foreground)"
            >
                Клиенти
            </text>
            <rect
                x="330"
                y="18"
                width="70"
                height="20"
                rx="7"
                fill="var(--muted)"
            />
            <text
                x="365"
                y="32"
                fontSize="7.5"
                textAnchor="middle"
                fill="var(--muted-foreground)"
            >
                Юни 2026
            </text>

            {rows.map((row, index) => {
                const y = 52 + index * 36;

                return (
                    <g key={row.name}>
                        <circle
                            cx="32"
                            cy={y + 14}
                            r="12"
                            fill={TINTS[index]}
                            opacity="0.16"
                        />
                        <text
                            x="32"
                            y={y + 18}
                            fontSize="9"
                            fontWeight="600"
                            textAnchor="middle"
                            fill={TINTS[index]}
                        >
                            {row.name.slice(0, 1)}
                        </text>
                        <text
                            x="54"
                            y={y + 12}
                            fontSize="9"
                            fill="var(--foreground)"
                        >
                            {row.name}
                        </text>
                        <rect
                            x="54"
                            y={y + 18}
                            width="250"
                            height="6"
                            rx="3"
                            fill="var(--muted)"
                        />
                        <rect
                            x="54"
                            y={y + 18}
                            width={250 * row.w}
                            height="6"
                            rx="3"
                            fill={TINTS[index]}
                        />
                        <text
                            x="396"
                            y={y + 16}
                            fontSize="9"
                            textAnchor="end"
                            fontWeight="600"
                            fill="var(--foreground)"
                        >
                            {row.v.toLocaleString('bg-BG')} €
                        </text>
                    </g>
                );
            })}
        </>
    );
}

function Reports() {
    const rows = [
        {
            name: 'Оборотна ведомост',
            file: 'OV-2026-06.xls',
            tint: 'var(--chart-1)',
        },
        {
            name: 'Оборотна по сметки',
            file: 'OVS-2026-06.xls',
            tint: 'var(--chart-6)',
        },
        {
            name: 'Хронологична ведомост',
            file: 'HV-2026-06.xls',
            tint: 'var(--chart-3)',
        },
    ];

    return (
        <>
            <text
                x="20"
                y="32"
                fontSize="10"
                fontWeight="600"
                fill="var(--foreground)"
            >
                Юни 2026
            </text>
            <line x1="20" y1="44" x2="400" y2="44" stroke="var(--border)" />

            {rows.map((row, index) => {
                const y = 52 + index * 48;

                return (
                    <g key={row.file}>
                        <rect
                            x="20"
                            y={y}
                            width="380"
                            height="40"
                            rx="9"
                            fill="var(--background)"
                            stroke="var(--border)"
                        />
                        <rect
                            x="32"
                            y={y + 10}
                            width="20"
                            height="20"
                            rx="5"
                            fill={row.tint}
                            opacity="0.16"
                        />
                        <rect
                            x="38"
                            y={y + 15}
                            width="8"
                            height="10"
                            rx="1.5"
                            fill={row.tint}
                        />
                        <text
                            x="62"
                            y={y + 18}
                            fontSize="9"
                            fontWeight="600"
                            fill="var(--foreground)"
                        >
                            {row.name}
                        </text>
                        <text
                            x="62"
                            y={y + 30}
                            fontSize="7.5"
                            fill="var(--muted-foreground)"
                        >
                            {row.file}
                        </text>
                        <rect
                            x="272"
                            y={y + 12}
                            width="52"
                            height="16"
                            rx="6"
                            fill="var(--positive)"
                            opacity="0.14"
                        />
                        <text
                            x="298"
                            y={y + 23}
                            fontSize="7"
                            textAnchor="middle"
                            fill="var(--positive)"
                        >
                            Публикувана
                        </text>
                        <rect
                            x="336"
                            y={y + 12}
                            width="52"
                            height="16"
                            rx="6"
                            fill="var(--primary)"
                            opacity="0.12"
                        />
                        <text
                            x="362"
                            y={y + 23}
                            fontSize="7"
                            textAnchor="middle"
                            fill="var(--primary)"
                        >
                            Изтегли
                        </text>
                    </g>
                );
            })}
        </>
    );
}

function Documents() {
    const folders = [
        {
            label: '2026',
            files: '18 файла',
            mix: [TINTS[2], TINTS[0], TINTS[3]],
        },
        { label: '2025', files: '42 файла', mix: [TINTS[1], TINTS[2]] },
    ];

    const files = [
        { name: 'фактура 1024.pdf', kind: 'Фактура', tint: TINTS[2] },
        { name: 'отчет юни.pdf', kind: 'Отчет касов апарат', tint: TINTS[3] },
    ];

    return (
        <>
            <text
                x="20"
                y="30"
                fontSize="10"
                fontWeight="600"
                fill="var(--foreground)"
            >
                Папки по месеци
            </text>

            {folders.map((folder, index) => (
                <g key={folder.label}>
                    <rect
                        x={20 + index * 124}
                        y="42"
                        width="112"
                        height="56"
                        rx="9"
                        fill="var(--background)"
                        stroke="var(--border)"
                    />
                    <path
                        d={`M${32 + index * 124} 60 h10 l3 4 h11 v16 h-24 z`}
                        fill="var(--primary)"
                        opacity="0.5"
                    />
                    <text
                        x={68 + index * 124}
                        y="66"
                        fontSize="9"
                        fontWeight="600"
                        fill="var(--foreground)"
                    >
                        {folder.label}
                    </text>
                    <text
                        x={68 + index * 124}
                        y="78"
                        fontSize="7"
                        fill="var(--muted-foreground)"
                    >
                        {folder.files}
                    </text>
                    {folder.mix.map((tint, dot) => (
                        <circle
                            key={tint}
                            cx={70 + index * 124 + dot * 7}
                            cy="88"
                            r="2.5"
                            fill={tint}
                        />
                    ))}
                </g>
            ))}

            <rect
                x="268"
                y="42"
                width="132"
                height="56"
                rx="9"
                fill="var(--primary)"
                opacity="0.1"
            />
            <path
                d="M334 62 v14 M328 68 l6 -6 l6 6"
                stroke="var(--primary)"
                strokeWidth="2"
                fill="none"
                strokeLinecap="round"
            />
            <text
                x="334"
                y="90"
                fontSize="7.5"
                textAnchor="middle"
                fill="var(--primary)"
            >
                Качване
            </text>

            {files.map((file, index) => {
                const y = 112 + index * 44;

                return (
                    <g key={file.name}>
                        <rect
                            x="20"
                            y={y}
                            width="380"
                            height="36"
                            rx="9"
                            fill="var(--background)"
                            stroke="var(--border)"
                        />
                        <rect
                            x="32"
                            y={y + 8}
                            width="18"
                            height="20"
                            rx="5"
                            fill={file.tint}
                            opacity="0.16"
                        />
                        <rect
                            x="37"
                            y={y + 13}
                            width="8"
                            height="10"
                            rx="1.5"
                            fill={file.tint}
                        />
                        <text
                            x="60"
                            y={y + 16}
                            fontSize="8.5"
                            fill="var(--foreground)"
                        >
                            {file.name}
                        </text>
                        <text
                            x="60"
                            y={y + 27}
                            fontSize="7"
                            fill="var(--muted-foreground)"
                        >
                            417 KB
                        </text>
                        <rect
                            x="280"
                            y={y + 10}
                            width="74"
                            height="16"
                            rx="6"
                            fill={file.tint}
                            opacity="0.14"
                        />
                        <text
                            x="317"
                            y={y + 21}
                            fontSize="7"
                            textAnchor="middle"
                            fill={file.tint}
                        >
                            {file.kind}
                        </text>
                    </g>
                );
            })}
        </>
    );
}
