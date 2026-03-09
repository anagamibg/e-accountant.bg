/**
 * The second factor, drawn: a phone holding a six-digit code.
 *
 * The security card is the one place on the page where a picture explains
 * faster than a sentence — everybody has typed one of these.
 */
export function TwoFactorArt() {
    return (
        <svg
            viewBox="0 0 220 150"
            aria-hidden="true"
            className="h-auto w-full max-w-[220px] font-sans"
        >
            <rect
                x="12"
                y="14"
                width="74"
                height="126"
                rx="12"
                fill="currentColor"
                opacity="0.12"
            />
            <rect
                x="18"
                y="20"
                width="62"
                height="114"
                rx="9"
                fill="#fff"
                opacity="0.95"
            />
            <rect
                x="38"
                y="24"
                width="22"
                height="4"
                rx="2"
                fill="#0b1b3a"
                opacity="0.25"
            />

            <rect
                x="26"
                y="40"
                width="46"
                height="8"
                rx="4"
                fill="#0b1b3a"
                opacity="0.14"
            />
            {[0, 1, 2, 3, 4, 5].map((index) => (
                <rect
                    key={index}
                    x={26 + (index % 3) * 16}
                    y={58 + Math.floor(index / 3) * 22}
                    width="13"
                    height="18"
                    rx="4"
                    fill="#1760d9"
                    opacity={index < 4 ? 0.85 : 0.22}
                />
            ))}
            <rect x="26" y="108" width="46" height="12" rx="6" fill="#1760d9" />

            <g opacity="0.95">
                <circle cx="158" cy="72" r="40" fill="#fff" opacity="0.18" />
                <path
                    d="M158 38 l28 12 v22 c0 20 -12 32 -28 38 c-16 -6 -28 -18 -28 -38 v-22 z"
                    fill="#fff"
                    opacity="0.92"
                />
                <path
                    d="M146 72 l8 9 l17 -19"
                    stroke="#1760d9"
                    strokeWidth="5"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                    fill="none"
                />
            </g>
        </svg>
    );
}
