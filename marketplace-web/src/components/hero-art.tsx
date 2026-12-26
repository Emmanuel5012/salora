import { iconPath, type IconName } from './icon';

// Nigeria's border as [longitude, latitude], from Natural Earth's 1:110m map (public domain).
const BORDER: [number, number][] = [
  [8.5, 4.77], [7.46, 4.41], [7.08, 4.46], [6.7, 4.24], [5.9, 4.26], [5.36, 4.89], [5.03, 5.61], [4.33, 6.27], [3.57, 6.26], [2.69, 6.26], [2.75, 7.87], [2.72, 8.51], [2.91, 9.14], [3.22, 9.44],
  [3.71, 10.06], [3.6, 10.33], [3.8, 10.73], [3.57, 11.33], [3.61, 11.66], [3.68, 12.55], [3.97, 12.96], [4.11, 13.53], [4.37, 13.75], [5.44, 13.87], [6.45, 13.49], [6.82, 13.12], [7.33, 13.1], [7.8, 13.34],
  [9.01, 12.83], [9.52, 12.85], [10.11, 13.28], [10.7, 13.25], [10.99, 13.39], [11.53, 13.33], [12.3, 13.04], [13.08, 13.6], [13.32, 13.56], [14.0, 12.46], [14.18, 12.48], [14.58, 12.09], [14.47, 11.9],
  [14.42, 11.57], [13.57, 10.8], [13.31, 10.16], [13.17, 9.64], [12.96, 9.42], [12.75, 8.72], [12.22, 8.31], [12.06, 7.8], [11.84, 7.4], [11.75, 6.98], [11.06, 6.64], [10.5, 7.06], [10.12, 7.04], [9.52, 6.45],
  [9.23, 6.44], [8.76, 5.48],
];
const SCALE = 38;
const at = (lon: number, lat: number): [number, number] => [Math.round((lon - 2.1) * SCALE), Math.round((14.3 - lat) * SCALE)];

function inside(lon: number, lat: number): boolean {
  let odd = false;
  for (let i = 0, j = BORDER.length - 1; i < BORDER.length; j = i++) {
    const [x1, y1] = BORDER[i]!;
    const [x2, y2] = BORDER[j]!;
    if (y1 > lat !== y2 > lat && lon < ((x2 - x1) * (lat - y1)) / (y2 - y1) + x1) odd = !odd;
  }
  return odd;
}

/** The country as one path of round dots, worked out once when the server starts. */
const DOTS = (() => {
  let d = '';
  for (let row = 0, lat = 13.8; lat > 4.2; lat -= 0.36, row++)
    for (let lon = 2.7 + (row % 2) * 0.21; lon < 14.6; lon += 0.42) if (inside(lon, lat)) d += `M${at(lon, lat).join(' ')}h0`;
  return d;
})();

const CITIES: [name: string, lon: number, lat: number, labelOnLeft?: boolean][] = [['Kano', 8.52, 12.0], ['Abuja', 7.49, 9.06], ['Lagos', 3.38, 6.52], ['Port Harcourt', 7.01, 4.82], ['Maiduguri', 13.15, 11.85, true]];
const TILES: { icon: IconName; x: number; y: number; ink: string }[] = [
  { icon: 'hospital', x: 84, y: 74, ink: '#4a48cc' },
  { icon: 'doctor', x: 296, y: 116, ink: '#1d6772' },
  { icon: 'flask', x: 300, y: 236, ink: '#8a4a08' },
  { icon: 'pill', x: 92, y: 206, ink: '#6a45c9' },
];

/** The home page's own drawing: a map of Nigeria with its large cities and the kinds of care to look for. Decorative, so hidden from screen readers. */
export function HeroArt() {
  return (
    <svg className="hero-art" viewBox="20 0 480 390" fill="none" aria-hidden="true" focusable="false">
      <path d={DOTS} stroke="#fff" strokeOpacity=".34" strokeWidth="7" strokeLinecap="round" />
      <path d="M49 296C90 214 146 190 205 199S242 122 244 87M205 199c26 52 6 110-18 161M205 199c80-10 150-50 215-106" stroke="#fff" strokeOpacity=".55" strokeWidth="2" strokeDasharray="2 7" strokeLinecap="round" />
      {CITIES.map(([name, lon, lat, left]) => {
        const [x, y] = at(lon, lat);
        return (
          <g key={name}>
            <circle cx={x} cy={y} r="13" fill="#fff" fillOpacity=".25" />
            <circle cx={x} cy={y} r="6.500" fill="#f8b26a" stroke="#fff" strokeWidth="2.500" />
            <text x={left ? x - 18 : x + 18} y={y + 5} textAnchor={left ? 'end' : 'start'} fill="#fff" fontSize="15" fontWeight="700">
              {name}
            </text>
          </g>
        );
      })}
      {TILES.map((t) => (
        <g key={t.icon}>
          <rect x={t.x} y={t.y + 5} width="58" height="58" rx="18" fill="#171527" fillOpacity=".18" />
          <rect x={t.x} y={t.y} width="58" height="58" rx="18" fill="#fff" />
          <svg x={t.x + 14} y={t.y + 14} width="30" height="30" viewBox="0 0 24 24" stroke={t.ink} strokeWidth="1.800" strokeLinecap="round" strokeLinejoin="round">
            <path d={iconPath(t.icon)} />
          </svg>
        </g>
      ))}
    </svg>
  );
}

/** Beside "How booking works": a day, a time and an answer. It shows no real place, price or person. */
export function BookingArt() {
  return (
    <svg className="booking-art" viewBox="0 0 420 330" fill="none" aria-hidden="true" focusable="false">
      <rect x="38" y="30" width="300" height="252" rx="26" fill="#2d2c72" fillOpacity=".08" />
      <rect x="30" y="20" width="300" height="252" rx="26" fill="#fff" />
      <rect x="54" y="46" width="112" height="13" rx="6.500" fill="#2d2c72" />
      <rect x="54" y="69" width="74" height="9" rx="4.500" fill="#cbc8f6" />
      {[0, 1, 2, 3].map((n) => (
        <g key={n}>
          <rect x={54 + n * 64} y="98" width="54" height="66" rx="16" fill={n === 1 ? '#5b5bea' : '#f2f1fd'} />
          <rect x={69 + n * 64} y="112" width="24" height="7" rx="3.500" fill={n === 1 ? '#cbc8f6' : '#b9b6ff'} />
          <rect x={71 + n * 64} y="128" width="20" height="20" rx="7" fill={n === 1 ? '#fff' : '#8b89d9'} />
        </g>
      ))}
      {[0, 1, 2].map((n) => (
        <g key={n}>
          <rect x={54 + n * 85} y="184" width="75" height="30" rx="15" fill={n === 2 ? '#edebfd' : '#fff'} stroke={n === 2 ? '#5b5bea' : '#dedbf0'} strokeWidth="2" />
          <rect x={74 + n * 85} y="195" width="35" height="8" rx="4" fill={n === 2 ? '#4a48cc' : '#a9a6c4'} />
        </g>
      ))}
      <rect x="54" y="230" width="245" height="24" rx="12" fill="#5b5bea" />
      <rect x="246" y="216" width="154" height="78" rx="22" fill="#171527" fillOpacity=".12" />
      <rect x="240" y="208" width="154" height="78" rx="22" fill="#fff" stroke="#bfe3cd" strokeWidth="2" />
      <circle cx="276" cy="247" r="19" fill="#63b786" />
      <path d="m268 247 6 6 11-12" stroke="#fff" strokeWidth="4" strokeLinecap="round" strokeLinejoin="round" />
      <rect x="306" y="232" width="66" height="10" rx="5" fill="#1f6b41" />
      <rect x="306" y="250" width="46" height="8" rx="4" fill="#bfe3cd" />
    </svg>
  );
}
