<script setup>
import { ref } from "vue";
import { Head } from "@inertiajs/vue3";
import BrandHeader from "@/Components/PortalBrandHeader.vue";
import BrandFooter from "@/Components/PortalBrandFooter.vue";
import { CheckCircle2 } from "lucide-vue-next";

// Shown in place of a tenant, owner or vendor portal once its work order is
// closed. It names nobody and nothing: whoever holds the link learns only that
// the request is closed.
const isDark = ref(true);
</script>

<template>
    <div :class="isDark ? 'dark' : ''">
        <Head title="Request closed" />
        <div class="min-h-screen bg-muted dark:bg-neutral-950">
            <div class="mx-auto w-full max-w-md px-4 py-5 space-y-4">
                <div
                    class="rounded-lg border bg-card text-card-foreground shadow-sm overflow-hidden"
                >
                    <BrandHeader :is-dark="isDark" @toggle-theme="isDark = !isDark" />
                    <div class="px-6 py-10 text-center">
                        <CheckCircle2 class="mx-auto h-10 w-10 text-primary" />
                        <h1 class="mt-4 text-xl font-bold text-foreground">
                            This request is closed
                        </h1>
                        <p class="mt-2 text-sm text-muted-foreground">
                            Please contact our office if you still need help.
                        </p>
                    </div>
                </div>
                <BrandFooter />
            </div>
        </div>
    </div>
</template>
