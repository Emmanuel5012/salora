/** The home page's own drawing: a hospital, a place marker and a calendar. Decorative, so it is hidden from screen readers. */
export function HeroArt() {
  return (
    <svg className="hero-art" viewBox="0 0 480 340" fill="none" aria-hidden="true" focusable="false">
      <circle cx="262" cy="176" r="150" fill="#fff" opacity=".08" />
      <circle cx="262" cy="176" r="108" fill="#fff" opacity=".08" />
      <path d="M40 300h410" stroke="#fff" strokeOpacity=".5" strokeWidth="3" strokeLinecap="round" />
      {/* trees */}
      <path d="M92 300v-30M412 300v-34" stroke="#c9f0d6" strokeWidth="5" strokeLinecap="round" />
      <circle cx="92" cy="252" r="26" fill="#63b786" />
      <circle cx="412" cy="246" r="30" fill="#63b786" />
      {/* the building */}
      <path d="M136 300V190a10 10 0 0 1 10-10h54v120Z" fill="#e4e1fc" />
      <path d="M318 300V200a10 10 0 0 1 10-10h44a10 10 0 0 1 10 10v100Z" fill="#e4e1fc" />
      <path d="M190 300V96a14 14 0 0 1 14-14h110a14 14 0 0 1 14 14v204Z" fill="#fff" />
      <rect x="236" y="104" width="46" height="46" rx="12" fill="#5b5bea" />
      <path d="M259 115v24M247 127h24" stroke="#fff" strokeWidth="7" strokeLinecap="round" />
      <path d="M236 300v-42a10 10 0 0 1 10-10h26a10 10 0 0 1 10 10v42Z" fill="#2d2c72" />
      <path d="M259 248v52" stroke="#6f6dc4" strokeWidth="2" />
      <g fill="#b9b6ff">
        <rect x="208" y="168" width="20" height="24" rx="4" />
        <rect x="249" y="168" width="20" height="24" rx="4" />
        <rect x="290" y="168" width="20" height="24" rx="4" />
        <rect x="208" y="208" width="20" height="24" rx="4" />
        <rect x="249" y="208" width="20" height="24" rx="4" />
        <rect x="290" y="208" width="20" height="24" rx="4" />
        <rect x="152" y="202" width="18" height="22" rx="4" />
        <rect x="152" y="240" width="18" height="22" rx="4" />
        <rect x="342" y="212" width="18" height="22" rx="4" />
        <rect x="342" y="250" width="18" height="22" rx="4" />
      </g>
      {/* the place marker */}
      <path d="M96 172s34-31 34-60a34 34 0 1 0-68 0c0 29 34 60 34 60Z" fill="#f89a45" />
      <circle cx="96" cy="112" r="13" fill="#fff" />
      {/* the calendar */}
      <rect x="352" y="52" width="104" height="100" rx="16" fill="#fff" />
      <path d="M352 68a16 16 0 0 1 16-16h72a16 16 0 0 1 16 16v14H352Z" fill="#3e3a93" />
      <path d="M378 44v16M430 44v16" stroke="#2d2c72" strokeWidth="5" strokeLinecap="round" />
      <path d="m386 116 13 13 25-26" stroke="#5b5bea" strokeWidth="8" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}
