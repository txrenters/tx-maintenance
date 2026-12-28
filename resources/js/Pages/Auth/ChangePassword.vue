<script setup>
import { Link, useForm } from "@inertiajs/vue3";
import AuthLayout from "@/Layouts/AuthLayout.vue";
import { Loader2 } from "lucide-vue-next";

defineOptions({ layout: AuthLayout });

defineProps({
  email: String,
});

const form = useForm({
  password: "",
  password_confirmation: "",
});

const submit = () => {
  form.post(route("password.change.update"), {
    onFinish: () => form.reset("password", "password_confirmation"),
  });
};
</script>
<template>
  <Head title="Set a new password" />
  <Card>
    <CardHeader class="text-center">
      <CardTitle class="text-xl"> Set a new password </CardTitle>
      <CardDescription>
        Your password is the same as your email ({{ email }}). To keep your account
        safe, please set a new one before you continue.
      </CardDescription>
    </CardHeader>
    <CardContent>
      <form @submit.prevent="submit">
        <div class="grid gap-4">
          <div class="grid gap-2">
            <Label for="password">New password</Label>
            <Input
              id="password"
              v-model="form.password"
              type="password"
              class="mt-1 block w-full"
              required
              autofocus
              autocomplete="new-password"
            />
            <Label v-if="form.errors.password" class="text-xs text-destructive">{{
              form.errors.password
            }}</Label>
          </div>

          <div class="grid gap-2">
            <Label for="password_confirmation">Confirm new password</Label>
            <Input
              id="password_confirmation"
              v-model="form.password_confirmation"
              type="password"
              class="mt-1 block w-full"
              required
              autocomplete="new-password"
            />
          </div>

          <div class="flex items-center justify-between mt-4">
            <Link
              :href="route('logout')"
              method="post"
              as="button"
              type="button"
              class="text-sm text-muted-foreground underline underline-offset-4 hover:text-primary"
            >
              Log out
            </Link>
            <Button type="submit" :disabled="form.processing">
              <Loader2 v-if="form.processing" class="w-4 h-4 animate-spin" />
              Save password
            </Button>
          </div>
        </div>
      </form>
    </CardContent>
  </Card>
</template>
