/** 星の位置（x・y・大きさ）。暗い見た目のときだけ見える */
const STARS = [
    [90, 70, 2], [190, 150, 1.5], [270, 50, 1.8], [360, 120, 2.4], [455, 60, 1.4], [540, 160, 1.6], [620, 45, 2], [700, 110, 1.4],
    [1010, 60, 2.2], [1090, 140, 1.6], [1150, 45, 1.5], [140, 230, 1.4], [420, 215, 1.6], [980, 190, 1.4],
] as const;

/**
 * priv8: 選んだ色で描く、ホームの大きな絵（look-reach）。写真の空と緑は、黒と赤の SNS にも残ってしまうので、色を選んだサイトではこちらを出す。
 * 塗りは resources/css/priv8-look-landscape.css。飾りなので読み上げない
 */
export function Priv8LookLandscape() {
    return (
        <svg viewBox="0 0 1200 630" preserveAspectRatio="xMidYMid slice" aria-hidden="true" className="priv8-land absolute inset-0 size-full">
            <defs>
                <linearGradient id="priv8-land-air" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0" className="priv8-land-sky" />
                    <stop offset="0.72" className="priv8-land-glow" />
                </linearGradient>
                <radialGradient id="priv8-land-halo">
                    <stop offset="0" className="priv8-land-sun" stopOpacity="0.55" />
                    <stop offset="1" className="priv8-land-sun" stopOpacity="0" />
                </radialGradient>
            </defs>
            <rect width="1200" height="630" fill="url(#priv8-land-air)" />
            <g className="priv8-land-star">
                {STARS.map(([x, y, r]) => (
                    <circle key={x} cx={x} cy={y} r={r} />
                ))}
            </g>
            <circle cx="850" cy="215" r="210" fill="url(#priv8-land-halo)" />
            <circle cx="850" cy="215" r="58" className="priv8-land-sun" />
            <path d="M0 330 L130 262 L215 300 L345 196 L470 292 L560 252 L700 338 L830 276 L960 322 L1085 236 L1200 300 V630 H0Z" className="priv8-land-1" />
            <path d="M0 392 C120 340 230 336 350 376 S600 432 730 376 S1010 316 1200 384 V630 H0Z" className="priv8-land-2" />
            <path d="M0 452 C170 404 330 436 480 458 S800 484 940 436 S1110 412 1200 430 V630 H0Z" className="priv8-land-3" />
            <path d="M0 520 C210 470 420 520 620 514 S1010 476 1200 512 V630 H0Z" className="priv8-land-4" />
        </svg>
    );
}
