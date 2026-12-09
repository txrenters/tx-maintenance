<script setup>
import { ref, watch, onMounted, computed, nextTick } from "vue";
import { router, usePage } from "@inertiajs/vue3";
import axios from "axios";
import { DateTime } from "luxon";
import { Loader2 } from "lucide-vue-next";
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

const props = defineProps({
    ownerConversation: Array,
    workOrderOwners: Array,
    isLoading: Boolean,
    workOrder: Object,
});

const emit = defineEmits(["update-owner-convo"]);
const { toast } = useToast();

const messageBody = ref("");
const composer = ref(null);
const propertyAddress = computed(() =>
    (
        props.workOrder?.building?.address ||
        props.workOrder?.building?.name ||
        ""
    ).trim()
);
const refSuffix = computed(() => {
    const workOrderNo = props.workOrder?.work_order_no;
    if (!workOrderNo) return "";

    // An owner with several properties cannot tell which one a bare number
    // means, so the address follows it. Replies are still routed by the
    // "Ref: WO#<number>" part alone.
    return propertyAddress.value
        ? ` (Ref: WO#${workOrderNo} - ${propertyAddress.value})`
        : ` (Ref: WO#${workOrderNo})`;
});
const selectedOwner = ref("");
const owner_phone_number = ref("");
const { bottomAnchor, scrollToBottom } = useThreadScroll();

const page = usePage();
const woc = ref(props.workOrder.woc);
const woc_phone_number = ref(
    props.workOrder.woc?.woc_number?.twilio_phone_number?.phone_number
        ?? page.props.maintenance_twilio_phone_number
);

// Name the bubbles instead of printing raw numbers on every message.
const participants = computed(() =>
    buildParticipants([
        ...(props.workOrderOwners ?? []).map((owner) => ({
            phone: owner.phone,
            name: `${owner.first_name ?? ""} ${owner.last_name ?? ""}`.trim(),
            role: "Owner",
        })),
        {
            phone: woc_phone_number.value,
            name: woc.value?.name,
            role: "Coordinator",
            avatar: woc.value?.profile_photo_url,
        },
    ])
);

/**
 * Reply on one of the owner's bubbles: the To box takes that bubble's number
 * exactly as it texted in (an owner's second phone, say) and the owner it
 * belongs to is selected.
 */
const replyToBubble = ({ number }) => {
    const match = (props.workOrderOwners ?? []).find(
        (owner) => phoneKey(owner.phone) && phoneKey(owner.phone) === phoneKey(number)
    );

    owner_phone_number.value = number;

    if (match) {
        selectedOwner.value = String(match.id);
    }

    nextTick(() => composer.value?.focus());
};

watch(selectedOwner, (newOwner) => {
    if (newOwner) {
        const foundOwner = props.workOrderOwners.find(
            (owner) => owner.id == newOwner
        );

        // A number picked with Reply already belongs to this owner; keep it
        // as typed rather than swapping in the record's formatting.
        if (foundOwner && phoneKey(foundOwner.phone) === phoneKey(owner_phone_number.value)) {
            return;
        }

        owner_phone_number.value = foundOwner ? foundOwner.phone : "";
    }
});

// Preselect the first owner on the work order. An owner who is not on this
// list belongs to another work order, so their number must not stay in the To
// box: that sent a WO#44511 text to the owner of WO#44624 (2026-11-05).
watch(
    () => props.workOrderOwners,
    (owners) => {
        const isListed = owners?.some(
            (owner) => String(owner.id) === selectedOwner.value
        );

        if (isListed || (!selectedOwner.value && !owners?.length)) {
            return;
        }

        owner_phone_number.value = "";
        selectedOwner.value = owners?.length ? String(owners[0].id) : "";
    },
    { immediate: true }
);

const loading = ref(false);

// Manual counterpart of the automated owner appointment text (gated off in
// OwnerAppointmentNotificationService): one click fills the composer with the
// same canned wording, dated from the latest service schedule. Staff still
// review + Send; it never sends on its own.
const insertingAppointment = ref(false);

// Same tolerant parsing as the Service Schedule tab: the API may return ISO,
// MySQL datetime, or date-only strings.
const parseScheduleDate = (date) => {
    const iso = DateTime.fromISO(date, { zone: "utc" });
    if (iso.isValid) return iso;

    const sql = DateTime.fromSQL(date, { zone: "utc" });
    if (sql.isValid) return sql;

    return DateTime.fromFormat(String(date ?? ""), "yyyy-MM-dd", {
        zone: "utc",
    });
};

const formatAppointment = (schedule) => {
    if (!schedule?.scheduled_date) return "";

    const when = parseScheduleDate(schedule.scheduled_date);
    if (!when.isValid) return "";

    const day = when.toFormat("EEEE, MMMM d, yyyy");

    // A midnight timestamp means no time was picked, so show the date alone.
    return when.hour === 0 && when.minute === 0
        ? day
        : `${day} at ${when.toFormat("h:mm a")}`;
};

const latestSchedule = (schedules) => {
    let latest = null;
    let latestMillis = -Infinity;

    for (const schedule of Array.isArray(schedules) ? schedules : []) {
        if (!schedule?.scheduled_date || schedule.status === "cancelled") {
            continue;
        }

        const when = parseScheduleDate(schedule.scheduled_date);
        if (!when.isValid || when.toMillis() <= latestMillis) continue;

        latest = schedule;
        latestMillis = when.toMillis();
    }

    return latest;
};

const scheduleVendorName = (schedule, workOrderData) => {
    const direct = (schedule?.vendor?.name || "").trim();
    if (direct) return direct;

    const match = (workOrderData?.vendors ?? []).find(
        (vendor) => vendor.id === schedule?.vendor_id
    );

    return (
        (match?.name || match?.user?.name || "").trim() || "the assigned vendor"
    );
};

const insertAppointmentTemplate = async () => {
    if (insertingAppointment.value) return;
    insertingAppointment.value = true;

    try {
        const response = await axios.get(
            route("work_order.service_schedules", props.workOrder.id)
        );

        const schedule = latestSchedule(response.data?.service_schedules);

        if (!schedule) {
            toast({
                variant: "destructive",
                title: "No service schedule yet",
                description:
                    "Add a service schedule first so the message can include the appointment date.",
            });
            return;
        }

        const when = formatAppointment(schedule);
        const property = propertyAddress.value
            ? ` at ${propertyAddress.value}`
            : "";

        composer.value?.insert(
            [
                "Hello,",
                `The service appointment for your property${property} has been scheduled with ${scheduleVendorName(schedule, response.data)}.`,
                when ? `Scheduled Date: ${when}` : null,
                "If any major issues or additional repairs are identified during the visit related to the reported concern, please keep your phone lines available so we can reach out for approval before any additional work is performed, except in the case of an emergency repair that requires immediate action.",
                "We will keep you updated once the service has been completed.",
                "Thank you!",
            ]
                .filter(Boolean)
                .join("\n\n")
        );
    } catch (error) {
        console.error(error);
        toast({
            variant: "destructive",
            title: "Couldn't load the appointment",
            description: "Please try again, or type the message manually.",
        });
    } finally {
        insertingAppointment.value = false;
    }
};

// An owner with no phone on file is answered in their portal instead of by
// text.
const repliesInPortal = computed(
    () => !owner_phone_number.value && !!selectedOwner.value
);

const sendMessage = ({ text, files }) => {
    if (!owner_phone_number.value && !selectedOwner.value) {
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
    formData.append("receiver_phone_number", owner_phone_number.value);
    formData.append("work_order_id", props.workOrder.id);
    formData.append("conversation_type", "owner");

    if (repliesInPortal.value) {
        formData.append("owner_id", selectedOwner.value);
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
            emit("update-owner-convo");
            scrollToBottom(true);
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

onMounted(() => {
    scrollToBottom(true);
});

watch(
    () => props.ownerConversation,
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
                    Owner ↔ Coordinator
                </p>
                <div class="flex flex-wrap items-center justify-end gap-2">
                    <PortalLinkButton
                        v-if="workOrder?.id"
                        :work-order-id="workOrder.id"
                        audience="owner"
                    />
                    <IntakeNotifyButton
                        v-if="workOrder?.id"
                        :work-order-id="workOrder.id"
                        audience="owner"
                    />
                    <DownloadConversationPdfButton
                        :messages="ownerConversation"
                        title="Owner ↔ Coordinator"
                        :work-order="workOrder"
                        :our-number="woc_phone_number"
                        :participants="participants"
                    />
                    <AutomationToggle
                        v-if="workOrder?.id"
                        :work-order-id="workOrder.id"
                        channel="owner"
                    />
                </div>
            </div>

            <div
                class="text-muted-foreground mb-1 flex flex-wrap items-center gap-2 text-xs"
            >
                <span class="shrink-0">To</span>
                <Select v-model="selectedOwner">
                    <SelectTrigger class="h-8 w-[190px] text-xs">
                        <SelectValue placeholder="Select an owner" />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectGroup>
                            <template
                                v-for="owner in workOrderOwners"
                                :key="owner.id"
                            >
                                <SelectItem :value="String(owner.id)">
                                    {{ owner.first_name }}
                                    {{ owner.last_name }} -
                                    {{ owner?.phone || "no phone on file" }}
                                </SelectItem>
                            </template>
                        </SelectGroup>
                    </SelectContent>
                </Select>
                <Input
                    v-model="owner_phone_number"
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
                :messages="ownerConversation"
                :our-number="woc_phone_number"
                party="owner"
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
                    :messages="ownerConversation"
                    :sender="woc_phone_number"
                    :participants="participants"
                    replyable
                    @reply="replyToBubble"
                />
                <div ref="bottomAnchor" class="h-px" />
            </ScrollArea>

            <!-- Quick-insert templates -->
            <div class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    class="text-xs"
                    :disabled="insertingAppointment"
                    @click="insertAppointmentTemplate"
                >
                    <Loader2
                        v-if="insertingAppointment"
                        class="mr-1.5 h-3.5 w-3.5 animate-spin"
                    />
                    Insert appointment scheduled message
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
