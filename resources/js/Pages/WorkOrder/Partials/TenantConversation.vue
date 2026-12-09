<script setup>
import { ref, watch, onMounted, computed, nextTick } from "vue";
import { router, usePage } from "@inertiajs/vue3";
import { useToast } from "@/Components/ui/toast/use-toast";
import MessageCard from "@/Components/MessageCard.vue";
import { Button } from "@/Components/ui/button";
import { Input } from "@/Components/ui/input";
import { ScrollArea } from "@/Components/ui/scroll-area";
import { Skeleton } from "@/Components/ui/skeleton";
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/Components/ui/select";
import { Avatar, AvatarFallback, AvatarImage } from "@/Components/ui/avatar";
import AutomationToggle from "@/Components/WorkOrder/AutomationToggle.vue";
import DownloadConversationPdfButton from "@/Components/WorkOrder/DownloadConversationPdfButton.vue";
import IntakeNotifyButton from "@/Components/WorkOrder/IntakeNotifyButton.vue";
import PortalLinkButton from "@/Components/WorkOrder/PortalLinkButton.vue";
import AwaitingReplyBanner from "@/Components/WorkOrder/AwaitingReplyBanner.vue";
import MessageComposer from "@/Components/WorkOrder/MessageComposer.vue";
import { buildParticipants, phoneKey } from "@/utils/conversation";
import { useThreadScroll } from "@/composables/useThreadScroll";

const { toast } = useToast();

const props = defineProps({
    tenantConversation: Array,
    workOrderTenants: Array,
    isLoading: Boolean,
    workOrder: Object,
});
const emit = defineEmits(["update-tenant-convo"]);

const messageBody = ref("");
const composer = ref(null);
const refSuffix = computed(() => {
    const workOrderNo = props.workOrder?.work_order_no;
    if (!workOrderNo) return "";

    // Same footer as the owner tab: the property address follows the number.
    // Replies are still routed by the "Ref: WO#<number>" part alone.
    const address = (
        props.workOrder?.building?.address ||
        props.workOrder?.building?.name ||
        ""
    ).trim();

    return address
        ? ` (Ref: WO#${workOrderNo} - ${address})`
        : ` (Ref: WO#${workOrderNo})`;
});
const selectedTenant = ref("");
const tenant_phone_number = ref("");

// THMP (in-house) jobs are excluded from the automated tenant assignment
// message — THMP staff message the tenant manually. This one-click button fills
// the composer with the standard THMP wording (staff still review + Send; it
// never sends on its own). Shown only when THMP is an assigned vendor.
const THMP_NAME = "Texas Home Maintenance Pros";
const hasThmpVendor = computed(
    () =>
        Array.isArray(props.workOrder?.vendors) &&
        props.workOrder.vendors.some(
            (vendor) =>
                (vendor?.name || "").trim().toLowerCase() ===
                THMP_NAME.toLowerCase()
        )
);
const thmpRecipientFirstName = computed(() => {
    const selected = props.workOrderTenants?.find(
        (tenant) => tenant.id == selectedTenant.value
    );
    return (
        selected?.first_name ||
        props.workOrder?.requested?.first_name ||
        props.workOrder?.requested_by?.first_name ||
        ""
    ).trim();
});
const thmpPropertyAddress = computed(
    () =>
        props.workOrder?.requested?.address ||
        props.workOrder?.requested_by?.address ||
        props.workOrder?.building?.address ||
        props.workOrder?.building?.name ||
        "your home"
);
const insertThmpTemplate = () => {
    const name = thmpRecipientFirstName.value;
    const greeting = name ? `Hi ${name},` : "Hi,";
    const ref = props.workOrder?.work_order_no ?? props.workOrder?.id;
    composer.value?.insert(
        `${greeting}\n\nWe've assigned Texas Home Maintenance Pros to handle the repairs at ` +
            `${thmpPropertyAddress.value} under Work Order #${ref}. We will let you know once we ` +
            `receive the schedule updates from them. Thank you!`
    );
};

const { bottomAnchor, scrollToBottom } = useThreadScroll();

const page = usePage();
const woc = ref(props.workOrder.woc);
const woc_phone_number = ref(
    props.workOrder.woc?.woc_number?.twilio_phone_number?.phone_number
        ?? page.props.maintenance_twilio_phone_number
);

const participants = computed(() =>
    buildParticipants([
        ...(props.workOrderTenants ?? []).map((tenant) => ({
            phone: tenant.mobile_phone,
            name: `${tenant.first_name ?? ""} ${tenant.last_name ?? ""}`.trim(),
            role: "Tenant",
        })),
        {
            phone: woc_phone_number.value,
            name: woc.value?.name,
            role: "Coordinator",
            avatar: woc.value?.profile_photo_url,
        },
    ])
);

const loading = ref(false);

watch(selectedTenant, (newTenant) => {
    if (newTenant) {
        const foundTenant = props.workOrderTenants.find(
            (tenant) => tenant.id == newTenant
        );

        // A number picked with Reply already belongs to this tenant; keep it
        // as typed rather than swapping in the record's formatting.
        if (
            foundTenant &&
            phoneKey(foundTenant.mobile_phone) === phoneKey(tenant_phone_number.value)
        ) {
            return;
        }

        tenant_phone_number.value = foundTenant ? foundTenant.mobile_phone : "";
    }
});

/**
 * Reply on one of the tenant's bubbles: the To box takes that bubble's number
 * exactly as it texted in and the tenant it belongs to is selected.
 */
const replyToBubble = ({ number }) => {
    const match = (props.workOrderTenants ?? []).find(
        (tenant) =>
            phoneKey(tenant.mobile_phone) &&
            phoneKey(tenant.mobile_phone) === phoneKey(number)
    );

    tenant_phone_number.value = number;

    if (match) {
        selectedTenant.value = String(match.id);
    }

    nextTick(() => composer.value?.focus());
};

// Preselect the first tenant on the work order. Never the Requested By
// contact's number: that is often the owner, staff or a technician. A tenant
// who is not on this list belongs to another work order, so their number must
// not stay in the To box.
watch(
    () => props.workOrderTenants,
    (tenants) => {
        const isListed = tenants?.some(
            (tenant) => String(tenant.id) === selectedTenant.value
        );

        if (isListed || (!selectedTenant.value && !tenants?.length)) {
            return;
        }

        tenant_phone_number.value = "";
        selectedTenant.value = tenants?.length ? String(tenants[0].id) : "";
    },
    { immediate: true }
);

// A tenant with no phone on file is answered in their portal instead of by
// text: the tenant picked, else the one who requested the work.
const portalTenantId = computed(
    () => selectedTenant.value || props.workOrder?.tenant_id || ""
);
const repliesInPortal = computed(
    () => !tenant_phone_number.value && !!portalTenantId.value
);

const sendMessage = ({ text, files }) => {
    if (!tenant_phone_number.value && !portalTenantId.value) {
        toast({
            variant: "destructive",
            title: "Uh oh! Something went wrong.",
            description:
                "There was a problem with your request. Please select a receiver!",
        });

        return;
    }

    loading.value = true;

    const formData = new FormData();
    formData.append("text", text);
    formData.append("sender_phone_number", woc_phone_number.value);
    formData.append("receiver_phone_number", tenant_phone_number.value);
    formData.append("work_order_id", props.workOrder.id);
    formData.append("conversation_type", "tenant");

    if (repliesInPortal.value) {
        formData.append("tenant_id", portalTenantId.value);
    }

    files.forEach((file) => {
        formData.append("images[]", file);
    });

    router.post(route("work_order.conversation.send"), formData, {
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => {
            toast({
                title: "Success",
                description:
                    page.props.flash?.success ||
                    "Message sent. Delivery may take a moment.",
            });
            composer.value?.reset();
            scrollToBottom(true);
            emit("update-tenant-convo");
        },
        onError: (errors) => {
            const errorMessage =
                errors.message ||
                Object.values(errors)[0] ||
                "There was a problem with your request. Please try again!";
            toast({
                variant: "destructive",
                title: "Uh oh! Something went wrong.",
                description: errorMessage,
            });
        },
        onFinish: () => {
            loading.value = false;
        },
    });
};

// Scroll to the bottom when the component mounts or when the conversation updates
onMounted(() => {
    scrollToBottom(true);
});

watch(
    () => props.tenantConversation,
    () => {
        scrollToBottom();
    },
    { deep: true }
);
</script>

<template>
    <div>
        <div class="grid gap-3 px-6">
            <div class="mb-1 flex items-center justify-between gap-2">
                <p class="text-xs font-semibold uppercase tracking-wide">
                    Tenant ↔ Coordinator
                </p>
                <div class="flex flex-wrap items-center justify-end gap-2">
                    <PortalLinkButton
                        v-if="workOrder?.id"
                        :work-order-id="workOrder.id"
                        audience="tenant"
                    />
                    <IntakeNotifyButton
                        v-if="workOrder?.id"
                        :work-order-id="workOrder.id"
                        audience="tenant"
                    />
                    <DownloadConversationPdfButton
                        :messages="tenantConversation"
                        title="Tenant ↔ Coordinator"
                        :work-order="workOrder"
                        :our-number="woc_phone_number"
                        :participants="participants"
                    />
                    <AutomationToggle
                        v-if="workOrder?.id"
                        :work-order-id="workOrder.id"
                        channel="tenant"
                    />
                </div>
            </div>

            <div
                class="text-muted-foreground mb-1 flex flex-wrap items-center gap-2 text-xs"
            >
                <span class="shrink-0">To</span>
                <Select v-model="selectedTenant">
                    <SelectTrigger class="h-8 w-[190px] text-xs">
                        <SelectValue placeholder="Select a tenant" />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectGroup>
                            <template
                                v-for="tenant in workOrderTenants"
                                :key="tenant.id"
                            >
                                <SelectItem :value="String(tenant.id)">
                                    {{ tenant.first_name }}
                                    {{ tenant.last_name }} -
                                    {{
                                        tenant?.mobile_phone ||
                                        "no phone on file"
                                    }}
                                </SelectItem>
                            </template>
                        </SelectGroup>
                    </SelectContent>
                </Select>
                <Input
                    v-model="tenant_phone_number"
                    title="Include the country code, e.g. +1"
                    class="h-8 w-[150px] text-xs"
                />
                <span
                    v-if="repliesInPortal"
                    class="rounded bg-amber-100 px-2 py-0.5 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200"
                >
                    No phone: reply goes to their portal
                </span>
                <span
                    v-if="woc"
                    class="ml-auto flex min-w-0 items-center gap-1.5 truncate"
                >
                    <Avatar class="h-5 w-5">
                        <AvatarImage
                            v-if="woc?.profile_photo_url"
                            :src="woc.profile_photo_url"
                        />
                        <AvatarFallback>
                            {{ woc?.name?.charAt(0) }}
                        </AvatarFallback>
                    </Avatar>
                    <span class="truncate">
                        From {{ woc?.name }} · {{ woc_phone_number }}
                    </span>
                </span>
            </div>

            <AwaitingReplyBanner
                :messages="tenantConversation"
                :our-number="woc_phone_number"
                party="tenant"
            />

            <ScrollArea
                class="bg-secondary h-[50vh] max-h-[520px] min-h-[300px] rounded-md p-3"
            >
                <div v-if="isLoading" class="space-y-3">
                    <div
                        v-for="i in 5"
                        :key="i"
                        class="flex"
                        :class="i % 2 ? 'justify-start' : 'justify-end'"
                    >
                        <Skeleton
                            class="h-12 rounded-lg"
                            :class="i % 2 ? 'w-2/5' : 'w-1/3'"
                        />
                    </div>
                </div>
                <MessageCard
                    v-else
                    :messages="tenantConversation"
                    :sender="woc_phone_number"
                    :participants="participants"
                    replyable
                    @reply="replyToBubble"
                />
                <div ref="bottomAnchor" class="h-px" />
            </ScrollArea>

            <!-- Quick-insert templates -->
            <div v-if="hasThmpVendor" class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    class="text-xs"
                    @click="insertThmpTemplate"
                >
                    Insert THMP assignment message
                </Button>
            </div>

            <div class="mb-6 mt-2">
                <MessageComposer
                    ref="composer"
                    v-model="messageBody"
                    :ref-suffix="refSuffix"
                    :sending="loading"
                    @send="sendMessage"
                />
            </div>
        </div>
    </div>
</template>
