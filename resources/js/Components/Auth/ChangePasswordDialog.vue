<script setup>
import { useForm, usePage } from "@inertiajs/vue3";
import { Loader2 } from "lucide-vue-next";
import { ref, watch } from "vue";
import BotCheck from "@/Components/Auth/BotCheck.vue";

/**
 * Opens when sign-in is refused because the password is the email address, and
 * emails a link to choose a new one.
 */
const props = defineProps({
    /** What was typed on the login form, so it need not be typed again. */
    email: { type: String, default: "" },
});

const page = usePage();
const open = ref(false);
const sent = ref(false);
const message = ref("");
const botCheckToken = ref("");
const botCheckPending = ref(false);
const form = useForm({ email: "" });

watch(
    () => page.props.errors,
    (errors) => {
        if (!errors?.change_password) return;
        message.value = errors.change_password;
        form.email = props.email;
        form.clearErrors();
        sent.value = false;
        open.value = true;
    },
    { immediate: true },
);

const keepOpen = (event) => {
    if (!sent.value) event.preventDefault();
};

const sendLink = () => {
    form.transform((data) => ({
        ...data,
        "cf-turnstile-response": botCheckToken.value,
    })).post(route("password.email"), {
        preserveState: true,
        onSuccess: () => (sent.value = true),
    });
};
</script>
<template>
    <Dialog v-model:open="open">
        <!-- Stays open until the link is asked for: no Escape, outside click or X. -->
        <DialogContent
            :class="{ '[&>button]:hidden': !sent }"
            @escape-key-down="keepOpen"
            @pointer-down-outside="keepOpen"
            @interact-outside="keepOpen"
        >
            <DialogHeader>
                <DialogTitle>{{ sent ? "Check your email" : "Update your password" }}</DialogTitle>
                <DialogDescription>
                    {{
                        sent
                            ? "If that email has an account, a link to choose a new password is on its way. If nothing arrives, contact our office."
                            : message
                    }}
                </DialogDescription>
            </DialogHeader>
            <form v-if="!sent" class="grid gap-4" @submit.prevent="sendLink">
                <div class="grid gap-2">
                    <Label for="change-password-email">Email</Label>
                    <Input
                        id="change-password-email"
                        v-model="form.email"
                        type="email"
                        required
                        autocomplete="email"
                    />
                    <Label v-if="form.errors.email" class="text-xs text-destructive">{{
                        form.errors.email
                    }}</Label>
                </div>
                <BotCheck
                    v-model:token="botCheckToken"
                    v-model:pending="botCheckPending"
                    :processing="form.processing"
                    :error="form.errors.bot_check"
                />
                <DialogFooter>
                    <Button type="submit" :disabled="form.processing || botCheckPending">
                        <Loader2 v-if="form.processing" class="w-4 h-4 animate-spin" />
                        Email me a link
                    </Button>
                </DialogFooter>
            </form>
            <DialogFooter v-else>
                <Button type="button" @click="open = false">Done</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
