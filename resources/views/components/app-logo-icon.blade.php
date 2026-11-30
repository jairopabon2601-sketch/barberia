{{-- Poste de barbero (usa currentColor) --}}
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40" {{ $attributes }}>
    <defs><clipPath id="logo-pole"><rect x="13" y="6" width="14" height="28" rx="7"/></clipPath></defs>
    <rect x="11" y="3" width="18" height="4" fill="currentColor"/>
    <rect x="11" y="33" width="18" height="4" fill="currentColor"/>
    <rect x="13" y="6" width="14" height="28" rx="7" fill="none" stroke="currentColor" stroke-width="1.5"/>
    <g clip-path="url(#logo-pole)" fill="currentColor">
        <path d="M8 10 32 34 32 40 8 16Z"/>
        <path d="M8 -4 32 20 32 26 8 2Z"/>
    </g>
</svg>
