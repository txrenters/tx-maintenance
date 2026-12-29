<script setup>
import { useForm } from "@inertiajs/vue3";
import AuthLayout from "@/Layouts/AuthLayout.vue";
import { Loader2 } from "lucide-vue-next";
import { ref } from "vue";
import BotCheck from "@/Components/Auth/BotCheck.vue";
import ChangePasswordDialog from "@/Components/Auth/ChangePasswordDialog.vue";

defineOptions({ layout: AuthLayout });

defineProps({
    canResetPassword: Boolean,
    status: String,
});

const botCheckToken = ref("");
const botCheckPending = ref(false);

const form = useForm({
    email: "",
    password: "",
    remember: false,
});

const submit = () => {
    form.transform((data) => ({
        ...data,
        remember: form.remember ? "on" : "",
        "cf-turnstile-response": botCheckToken.value,
    })).post(route("login"), {
        onFinish: () => form.reset("password"),
    });
};
</script>
<template>
    <Head title="Login" />
    <Card>
        <CardHeader class="text-center">
            <CardTitle class="text-xl"> Welcome back!</CardTitle>
            <CardDescription> Login with your email account </CardDescription>
        </CardHeader>
        <CardContent>
            <div v-if="$page.props.portalEnabled" class="mb-6 grid gap-2">
                <Button as="a" href="/auth/portal/redirect" class="w-full">
                    Staff: sign in with TR Staff Portal
                </Button>
                <p class="text-center text-xs text-muted-foreground">
                    Vendors, tenants and owners: use your email and password below.
                </p>
            </div>
            <div v-if="status" class="mb-4 text-xs font-medium text-green-600">
                {{ status }}
            </div>
            <form @submit.prevent="submit">
                <div class="grid gap-6">
                    <div class="grid gap-2">
                        <div class="grid gap-2">
                            <Label html-for="email">Email</Label>
                            <Input
                                id="email"
                                type="email"
                                placeholder="m@example.com"
                                v-model="form.email"
                                required
                            />
                            <Label class="text-xs text-destructive">{{
                                form.errors.email
                            }}</Label>
                        </div>
                        <div class="grid gap-2">
                            <div class="flex items-center">
                                <Label html-for="password">Password</Label>
                                <Link
                                    class="ml-auto text-sm underline-offset-4 hover:underline"
                                    :href="route('password.request')"
                                >
                                    Forgot your password?
                                </Link>
                            </div>
                            <Input
                                id="password"
                                v-model="form.password"
                                type="password"
                                required
                            />
                        </div>
                        <div class="flex items-center space-x-2 mb-4">
                            <Checkbox
                                v-model="form.remember"
                                id="remember_me"
                            />
                            <label
                                for="remember_me"
                                class="text-sm font-medium leading-none peer-disabled:cursor-not-allowed peer-disabled:opacity-70"
                            >
                                Remember me
                            </label>
                        </div>
                        <BotCheck
                            v-model:token="botCheckToken"
                            v-model:pending="botCheckPending"
                            :processing="form.processing"
                            :error="form.errors.bot_check"
                        />
                        <Button
                            type="submit"
                            :disabled="form.processing || botCheckPending"
                            class="w-full"
                        >
                            <Loader2
                                v-if="form.processing"
                                class="w-4 h-4 animate-spin"
                            />
                            Login
                        </Button>
                    </div>
                </div>
            </form>
            <ChangePasswordDialog :email="form.email" />
        </CardContent>
    </Card>
</template>
