<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue';

/**
 * Cloudflare's check that a person is filling in the form. Shows nothing while
 * the check is off.
 */
type Turnstile = {
    render: (container: HTMLElement, options: Record<string, unknown>) => string | undefined;
    reset: (id: string) => void;
    remove: (id: string) => void;
};

const SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

const props = defineProps<{
    /** The form is being sent. Each check works once, so a new one follows. */
    processing: boolean;
    error?: string;
}>();

/** What to send with the form as cf-turnstile-response. */
const token = defineModel<string>('token', { default: '' });
/** True until the check is done, or cannot be; hold the submit button on it. */
const pending = defineModel<boolean>('pending', { default: false });

const page = usePage<{ botCheckSiteKey?: string | null }>();
const siteKey = computed(() => page.props.botCheckSiteKey);
const container = useTemplateRef<HTMLElement>('container');
const unavailable = ref(false);
let widget: string | undefined;
let unmounted = false;

const turnstile = () => (window as unknown as { turnstile?: Turnstile }).turnstile;

const load = (): Promise<void> => {
    if (turnstile()) return Promise.resolve();

    return new Promise((resolve, reject) => {
        // One that failed would never fire again, so it is taken out below.
        let script = document.querySelector<HTMLScriptElement>(`script[src="${SCRIPT_URL}"]`);

        if (!script) {
            script = document.createElement('script');
            script.src = SCRIPT_URL;
            script.async = true;
            document.head.appendChild(script);
        }

        script.addEventListener('load', () => resolve());
        script.addEventListener('error', () => {
            script.remove();
            reject(new Error('The bot check did not load.'));
        });
    });
};

const waitForNew = () => {
    token.value = '';
    pending.value = true;
};

const fail = () => {
    token.value = '';
    unavailable.value = true;
    pending.value = false;
};

onMounted(async () => {
    if (!siteKey.value) return;

    waitForNew();

    try {
        await load();
    } catch {
        return fail();
    }

    if (unmounted || !container.value) return;

    widget = turnstile()?.render(container.value, {
        sitekey: siteKey.value,
        size: 'flexible',
        theme: document.documentElement.classList.contains('dark') ? 'dark' : 'light',
        // The form sends the token itself, so no hidden field is needed.
        'response-field': false,
        callback: (value: string) => {
            token.value = value;
            unavailable.value = false;
            pending.value = false;
        },
        'expired-callback': waitForNew,
        'error-callback': fail,
    });
});

watch(
    () => props.processing,
    (processing, wasProcessing) => {
        if (wasProcessing && !processing && widget && !unmounted) {
            waitForNew();
            turnstile()?.reset(widget);
        }
    },
);

onBeforeUnmount(() => {
    unmounted = true;
    if (widget) turnstile()?.remove(widget);
});
</script>

<template>
    <div v-if="siteKey" class="grid gap-2">
        <div ref="container" />
        <p v-if="error || unavailable" class="text-xs text-destructive">{{ error ?? "The security check did not load. Turn off any ad blocker for this page and reload it." }}</p>
    </div>
</template>
