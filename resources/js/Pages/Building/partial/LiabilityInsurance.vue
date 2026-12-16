<script setup>
import { CheckCircle, ShieldCheck } from "lucide-vue-next";

const form = defineModel("form");
const emit = defineEmits(["sectionComplete"]);
const props = defineProps({
    completedSections: Array,
});
</script>
<template>
    <section id="liability_insurance">
        <Card>
            <CardHeader>
                <div class="flex items-center gap-3">
                    <div class="p-2 bg-sky-100 rounded-lg">
                        <ShieldCheck class="h-6 w-6 text-sky-600" />
                    </div>
                    <div>
                        <CardTitle>Liability Insurance</CardTitle>
                        <CardDescription class="mt-1">
                            Tell us who carries the liability insurance on
                            this property
                        </CardDescription>
                    </div>
                </div>
            </CardHeader>
            <CardContent class="space-y-6">
                <div class="space-y-2">
                    <label
                        for="liabilityInsuranceCompany"
                        class="text-sm font-medium"
                        >Liability Insurance Company</label
                    >
                    <Input
                        id="liabilityInsuranceCompany"
                        v-model="form.liabilityInsuranceCompany"
                        placeholder="e.g. State Farm"
                        maxlength="255"
                    />
                </div>

                <Button
                    @click="emit('sectionComplete', 'liability_insurance')"
                    :variant="
                        completedSections.includes('liability_insurance')
                            ? 'default'
                            : 'outline'
                    "
                    :class="[
                        'w-full sm:w-auto',
                        completedSections.includes('liability_insurance')
                            ? 'bg-green-600 hover:bg-green-700 text-white'
                            : '',
                    ]"
                    :disabled="completedSections.includes('liability_insurance')"
                >
                    <CheckCircle class="w-4 h-4 mr-2" />
                    {{
                        completedSections.includes("liability_insurance")
                            ? "Section Completed"
                            : "Mark Section Complete"
                    }}
                </Button>
            </CardContent>
        </Card>
    </section>
</template>
