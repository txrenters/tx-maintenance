<script setup>
/**
 * The app logo, for the sidebar and the sign-in pages. Until the middle of
 * January 2027 it is dressed for the New Year: a party hat on the first
 * letter, "2027" beside the name, a firework and confetti. It is drawn over
 * the image so the logo file itself (also used in emails and on the public
 * pages) stays as it is. The drawing shares the image's 487x128 box, so it
 * scales with the logo at any size.
 *
 * Every colour is a mid tone, so it reads on both the light and dark themes.
 */
defineProps({
    src: { type: String, required: true },
});

// Shown through 15 January 2027, then the plain logo returns by itself.
const NEW_YEAR_ENDS = new Date(2027, 0, 16);
const isFestive = new Date() < NEW_YEAR_ENDS;

const GOLD = "#f59e0b";
const RED = "#ef4444";
const SKY = "#38bdf8";
const GREEN = "#10b981";
const VIOLET = "#8b5cf6";
const PINK = "#ec4899";

// Rays of the firework, as angles around its centre.
const fireworkRays = [0, 45, 90, 135, 180, 225, 270, 315].map((angle, index) => ({
    angle,
    color: index % 2 === 0 ? GOLD : RED,
}));

// [x, y, turn, colour] — paper strips in the clear space around the letters.
const confettiStrips = [
    [128, 12, 30, RED], [176, 6, -20, SKY], [236, 8, 55, GREEN],
    [292, 5, -40, VIOLET], [346, 10, 20, PINK], [384, 30, -30, SKY],
    [482, 44, 35, GREEN], [6, 14, -25, PINK], [84, 44, 40, SKY],
    [40, 118, 25, GOLD], [112, 122, -35, RED], [196, 116, 50, VIOLET],
    [276, 122, -15, SKY], [352, 116, 35, GREEN], [424, 122, -45, PINK],
    [474, 114, 20, GOLD],
];

// [x, y, radius, colour]
const confettiDots = [
    [152, 22, 1.8, GOLD], [208, 4, 1.5, PINK], [264, 12, 1.7, RED],
    [318, 6, 1.5, GOLD], [372, 8, 1.6, GREEN], [116, 36, 1.5, VIOLET],
    [76, 116, 1.7, SKY], [154, 114, 1.5, GREEN], [236, 124, 1.6, PINK],
    [314, 114, 1.5, GOLD], [388, 124, 1.7, RED], [452, 116, 1.5, VIOLET],
];

// [x, y, size] — four-point sparkles around the year.
const sparkles = [
    [392, 14, 6], [480, 16, 5], [476, 4, 3],
];

const sparklePath = (x, y, size) => {
    const waist = size * 0.22;

    return `M${x} ${y - size} L${x + waist} ${y - waist} L${x + size} ${y} L${x + waist} ${y + waist} L${x} ${y + size} L${x - waist} ${y + waist} L${x - size} ${y} L${x - waist} ${y - waist} Z`;
};
</script>

<template>
    <div class="relative">
        <img :src="src" alt="Texas Renters Maintenance" />
        <svg
            v-if="isFestive"
            viewBox="0 0 487 128"
            class="pointer-events-none absolute inset-0 h-full w-full"
            aria-hidden="true"
            data-testid="festive-logo"
        >
            <defs>
                <clipPath id="new-year-hat-cone">
                    <path d="M13 54 L36 4 L59 54 Z" />
                </clipPath>
            </defs>

            <rect
                v-for="[x, y, turn, color] in confettiStrips"
                :key="`strip-${x}-${y}`"
                :x="x - 3.5"
                :y="y - 1.3"
                width="7"
                height="2.6"
                rx="0.8"
                :fill="color"
                :transform="`rotate(${turn} ${x} ${y})`"
            />
            <circle
                v-for="[x, y, radius, color] in confettiDots"
                :key="`dot-${x}-${y}`"
                :cx="x"
                :cy="y"
                :r="radius"
                :fill="color"
            />

            <g transform="translate(100 22)" stroke-width="2" stroke-linecap="round">
                <g
                    v-for="ray in fireworkRays"
                    :key="ray.angle"
                    :transform="`rotate(${ray.angle})`"
                >
                    <line x1="0" y1="-5" x2="0" y2="-11" :stroke="ray.color" />
                    <circle cx="0" cy="-15" r="1.3" :fill="ray.color" />
                </g>
            </g>

            <text
                x="435"
                y="42"
                text-anchor="middle"
                font-size="31"
                font-weight="900"
                font-family="ui-sans-serif, system-ui, 'Segoe UI', Arial, sans-serif"
                letter-spacing="1"
                :fill="GOLD"
                stroke="#b45309"
                stroke-width="0.9"
                paint-order="stroke"
            >
                2027
            </text>
            <path
                v-for="[x, y, size] in sparkles"
                :key="`sparkle-${x}-${y}`"
                :d="sparklePath(x, y, size)"
                :fill="GOLD"
            />

            <g transform="rotate(-14 36 54)">
                <path d="M13 54 L36 4 L59 54 Z" :fill="VIOLET" />
                <g
                    clip-path="url(#new-year-hat-cone)"
                    :stroke="GOLD"
                    stroke-width="5"
                >
                    <line x1="8" y1="50" x2="64" y2="36" />
                    <line x1="8" y1="34" x2="64" y2="20" />
                    <line x1="8" y1="18" x2="64" y2="4" />
                </g>
                <g :fill="PINK">
                    <circle
                        v-for="x in [15, 22, 29, 36, 43, 50, 57]"
                        :key="`frill-${x}`"
                        :cx="x"
                        cy="54"
                        r="4"
                    />
                </g>
                <circle cx="36" cy="5" r="6" :fill="GOLD" />
            </g>
        </svg>
    </div>
</template>
