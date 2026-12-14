<script setup>
/**
 * The app logo, for the sidebar and the sign-in pages. In December it wears
 * a Santa hat, snow on the letters and a few snowflakes, drawn over the image
 * so the logo file itself (also used in emails and on the public pages) stays
 * as it is. The drawing shares the image's 487x128 box, so it scales with the
 * logo at any size.
 *
 * Snow is white on the dark theme and icy blue on the light one, where white
 * would vanish against the background.
 */
defineProps({
    src: { type: String, required: true },
});

const DECEMBER = 11;
const isFestive = new Date().getMonth() === DECEMBER;

// One cap per flat letter top of "MAINTENANCE", measured from the image.
const snowCaps = [
    "M35 58 C35 53 38 52.5 43.5 52.5 C49 52.5 52 53 52 58 q-4.25 4.5 -8.5 0 q-4.25 2.5 -8.5 0 Z",
    "M73 58 C73 53 76 52.5 81.5 52.5 C87 52.5 90 53 90 58 q-4.25 4.5 -8.5 0 q-4.25 2.5 -8.5 0 Z",
    "M109 58 C109 53 112 52.5 116 52.5 C120 52.5 123 53 123 58 q-3.5 4.5 -7 0 q-3.5 2.5 -7 0 Z",
    "M130 58 C130 53 133 52.5 139 52.5 C145 52.5 148 53 148 58 q-4.5 4.5 -9 0 q-4.5 2.5 -9 0 Z",
    "M161 58 C161 53 164 52.5 168 52.5 C172 52.5 175 53 175 58 q-3.5 4.5 -7 0 q-3.5 2.5 -7 0 Z",
    "M179 58 C179 53 182 52.5 197.5 52.5 C213 52.5 216 53 216 58 q-4.625 4.5 -9.25 0 q-4.625 2.5 -9.25 0 q-4.625 4.5 -9.25 0 q-4.625 2.5 -9.25 0 Z",
    "M219 58 C219 53 222 52.5 234.5 52.5 C247 52.5 250 53 250 58 q-5.165 4.5 -10.33 0 q-5.165 2.5 -10.33 0 q-5.165 4.5 -10.33 0 Z",
    "M256 58 C256 53 259 52.5 265 52.5 C271 52.5 274 53 274 58 q-4.5 4.5 -9 0 q-4.5 2.5 -9 0 Z",
    "M287 58 C287 53 290 52.5 294 52.5 C298 52.5 301 53 301 58 q-3.5 4.5 -7 0 q-3.5 2.5 -7 0 Z",
    "M320 58 C320 53 323 52.5 329 52.5 C335 52.5 338 53 338 58 q-4.5 4.5 -9 0 q-4.5 2.5 -9 0 Z",
    "M357 58 C357 53 360 52.5 365.5 52.5 C371 52.5 374 53 374 58 q-4.25 4.5 -8.5 0 q-4.25 2.5 -8.5 0 Z",
    "M387 58 C387 53 390 52.5 394 52.5 C398 52.5 401 53 401 58 q-3.5 4.5 -7 0 q-3.5 2.5 -7 0 Z",
    "M415 58 C415 53 418 52.5 433 52.5 C448 52.5 451 53 451 58 q-4.5 4.5 -9 0 q-4.5 2.5 -9 0 q-4.5 4.5 -9 0 q-4.5 2.5 -9 0 Z",
    "M455 58 C455 53 458 52.5 470.5 52.5 C483 52.5 486 53 486 58 q-5.165 4.5 -10.33 0 q-5.165 2.5 -10.33 0 q-5.165 4.5 -10.33 0 Z",
];

// [x, y, radius]
const snowflakes = [
    [100, 10, 2.2], [118, 30, 1.4], [96, 40, 1.6], [150, 8, 1.5],
    [215, 6, 1.8], [262, 10, 1.3], [330, 8, 2], [392, 14, 1.6],
    [420, 34, 2.2], [452, 12, 1.4], [470, 40, 1.8], [440, 48, 1.2],
    [8, 8, 1.4], [88, 20, 1.2], [300, 4, 1.2], [478, 22, 1.3],
    [180, 100, 1.3], [60, 118, 1.6], [250, 122, 1.3], [340, 120, 1.8],
    [430, 124, 1.3], [130, 124, 1.2],
];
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
            <g
                class="fill-sky-100 stroke-sky-400 dark:fill-white dark:stroke-slate-300"
                stroke-width="1.4"
            >
                <path v-for="cap in snowCaps" :key="cap" :d="cap" />
            </g>
            <g class="fill-sky-400 dark:fill-white">
                <circle
                    v-for="[x, y, radius] in snowflakes"
                    :key="`${x}-${y}`"
                    :cx="x"
                    :cy="y"
                    :r="radius"
                />
            </g>
            <g transform="rotate(-14 36 54)">
                <path
                    d="M10 50 C 14 22, 38 2, 68 18 C 54 18, 56 36, 60 50 Z"
                    fill="#dc2626"
                />
                <path
                    d="M40 12 C 52 8, 62 12, 68 18 C 58 17, 56 26, 57 34 C 54 22, 48 15, 40 12 Z"
                    fill="#b91c1c"
                />
                <g
                    class="fill-sky-100 stroke-sky-400 dark:fill-white dark:stroke-slate-300"
                    stroke-width="1.8"
                >
                    <rect x="4" y="44" width="62" height="14" rx="7" />
                    <circle cx="70" cy="19" r="8" />
                </g>
            </g>
        </svg>
    </div>
</template>
