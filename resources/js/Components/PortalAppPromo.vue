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

const props = defineProps({
    app: { type: Object, default: null },
});

const stores = computed(() =>
    [
        { platform: "iPhone", store: "App Store", url: props.app?.app_store_url },
        { platform: "Android", store: "Google Play", url: props.app?.play_store_url },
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
        class="overflow-hidden rounded-lg border bg-card text-card-foreground shadow-sm"
    >
        <div class="flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <span
                    class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary"
                    aria-hidden="true"
                >
                    <Smartphone class="h-5 w-5" />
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
                    class="inline-flex min-h-11 flex-1 flex-col items-start justify-center rounded-md bg-primary px-4 py-1.5 text-primary-foreground transition-colors hover:bg-primary/90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background sm:min-w-[8.5rem] sm:flex-none"
                >
                    <span class="text-[10px] font-medium leading-tight opacity-80">{{ store.platform }}</span>
                    <span class="text-sm font-semibold leading-tight">{{ store.store }}</span>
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
