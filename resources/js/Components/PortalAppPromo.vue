<script setup>
/**
 * The "Get the TexasRenters app" card on the owner and tenant portals,
 * matching the block at the bottom of the emails that link to them. The links
 * come from config/client_app.php.
 *
 * The two store buttons sit beside the pitch; the how-to videos get their own
 * footer row so the buttons never wrap into a ragged line with them.
 */
import { computed } from "vue";
import { Play, Smartphone } from "lucide-vue-next";

/** Store marks as 24x24 single-colour paths, so they take the button's text colour. */
const APPLE_LOGO =
    "M12.152 6.896c-.948 0-2.415-1.078-3.96-1.04-2.04.027-3.91 1.183-4.961 3.014-2.117 3.675-.546 9.103 1.519 12.09 1.013 1.454 2.208 3.09 3.792 3.039 1.52-.065 2.09-.987 3.935-.987 1.831 0 2.35.987 3.96.948 1.637-.026 2.676-1.48 3.676-2.948 1.156-1.688 1.636-3.325 1.662-3.415-.039-.013-3.182-1.221-3.22-4.857-.026-3.04 2.48-4.494 2.597-4.559-1.429-2.09-3.623-2.324-4.39-2.376-2-.156-3.675 1.09-4.61 1.09zM15.53 3.83c.843-1.012 1.4-2.427 1.245-3.83-1.207.052-2.662.805-3.532 1.818-.78.896-1.454 2.338-1.273 3.714 1.338.104 2.715-.688 3.559-1.701";

const GOOGLE_PLAY_LOGO =
    "M22.018 13.298l-3.919 2.218-3.515-3.493 3.543-3.521 3.891 2.202a1.49 1.49 0 0 1 0 2.594zM1.337.924a1.486 1.486 0 0 0-.112.568v21.017c0 .217.045.419.124.6l11.155-11.087L1.337.924zm12.207 10.065l3.258-3.238L3.45.195a1.466 1.466 0 0 0-.946-.179l11.04 10.973zm0 2.067l-11 10.933c.298.036.612-.016.906-.183l13.324-7.54-3.23-3.21z";

const props = defineProps({
    app: { type: Object, default: null },
});

const stores = computed(() =>
    [
        {
            caption: "Download on the",
            store: "App Store",
            label: "Download on the App Store (iPhone)",
            url: props.app?.app_store_url,
            logo: APPLE_LOGO,
        },
        {
            caption: "Get it on",
            store: "Google Play",
            label: "Get it on Google Play (Android)",
            url: props.app?.play_store_url,
            logo: GOOGLE_PLAY_LOGO,
        },
    ].filter((store) => store.url)
);

const videos = computed(() =>
    [
        { label: "Watch the app video", url: props.app?.app_video_url },
        { label: "Watch how to sign up", url: props.app?.signup_video_url },
    ].filter((video) => video.url)
);
</script>

<template>
    <div
        v-if="stores.length"
        id="portal-app-promo"
        class="scroll-mt-4 overflow-hidden rounded-lg border bg-card text-card-foreground shadow-sm"
    >
        <div class="flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <span
                    class="relative flex h-11 w-11 shrink-0 items-center justify-center rounded-xl border bg-white shadow-sm"
                    aria-hidden="true"
                >
                    <img src="/tx-app-mark.png" alt="" class="h-7 w-7 object-contain" />
                    <span
                        class="absolute -bottom-1.5 -right-1.5 flex h-[18px] w-[18px] items-center justify-center rounded-full bg-primary text-primary-foreground ring-2 ring-card"
                    >
                        <Smartphone class="h-2.5 w-2.5" />
                    </span>
                </span>
                <div class="min-w-0">
                    <p class="text-sm font-semibold">Get the TexasRenters app</p>
                    <p class="mt-1 text-xs leading-relaxed text-muted-foreground">
                        Follow your maintenance requests, message our team and find
                        your documents from your phone.
                    </p>
                </div>
            </div>

            <div class="flex shrink-0 gap-2">
                <a
                    v-for="store in stores"
                    :key="store.store"
                    :href="store.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    :aria-label="store.label"
                    class="inline-flex min-h-11 flex-1 items-center gap-2.5 rounded-md bg-primary px-3.5 py-1.5 text-primary-foreground transition-colors hover:bg-primary/90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background sm:min-w-[9.5rem] sm:flex-none"
                >
                    <svg viewBox="0 0 24 24" class="h-5 w-5 shrink-0" fill="currentColor" aria-hidden="true">
                        <path :d="store.logo" />
                    </svg>
                    <span class="flex flex-col items-start">
                        <span class="text-[10px] font-medium leading-tight opacity-80">{{ store.caption }}</span>
                        <span class="text-sm font-semibold leading-tight">{{ store.store }}</span>
                    </span>
                </a>
            </div>
        </div>

        <div
            v-if="videos.length"
            class="grid grid-cols-2 items-center gap-x-4 border-t bg-muted/40 px-5 py-2 sm:flex sm:flex-wrap sm:gap-x-5"
        >
            <span class="hidden text-xs text-muted-foreground sm:inline">New to the app?</span>
            <a
                v-for="video in videos"
                :key="video.label"
                :href="video.url"
                target="_blank"
                rel="noopener noreferrer"
                class="inline-flex min-h-9 items-center gap-1.5 rounded text-xs font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            >
                <Play class="h-3.5 w-3.5" aria-hidden="true" />
                {{ video.label }}
            </a>
        </div>
    </div>
</template>
