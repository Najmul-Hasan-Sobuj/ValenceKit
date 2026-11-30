<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Building2 } from '@lucide/vue';
import { watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Drawer,
    DrawerContent,
    DrawerDescription,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import {
    store,
    update,
} from '@/actions/App/Http/Controllers/Admin/LeadController';

type EditableLead = {
    id: number;
    name: string;
    phone: string | null;
    email: string | null;
    address: string | null;
    website: string | null;
    maps_url: string | null;
    category: string | null;
    rating: number | null;
    review_count: number | null;
    stage: string;
    details: { description?: string | null; [key: string]: unknown } | null;
};
const props = defineProps<{ open: boolean; lead: EditableLead | null }>();
const emit = defineEmits<{ 'update:open': [value: boolean] }>();
const form = useForm({
    name: '',
    phone: '',
    email: '',
    address: '',
    website: '',
    maps_url: '',
    category: '',
    rating: '',
    review_count: '',
    details: { description: '' },
    stage: 'new',
});
watch(
    () => props.open,
    (open) => {
        if (!open) return;
        form.defaults({
            name: props.lead?.name ?? '',
            phone: props.lead?.phone ?? '',
            email: props.lead?.email ?? '',
            address: props.lead?.address ?? '',
            website: props.lead?.website ?? '',
            maps_url: props.lead?.maps_url ?? '',
            category: props.lead?.category ?? '',
            rating: props.lead?.rating?.toString() ?? '',
            review_count: props.lead?.review_count?.toString() ?? '',
            details: { description: props.lead?.details?.description ?? '' },
            stage: props.lead?.stage ?? 'new',
        });
        form.reset();
        form.clearErrors();
    },
);
function submit(): void {
    form.transform(({ stage, ...data }) => ({
        ...data,
        rating: data.rating === '' ? null : Number(data.rating),
        review_count:
            data.review_count === '' ? null : Number(data.review_count),
        details: {
            ...props.lead?.details,
            description: data.details.description || null,
        },
        ...(props.lead ? { stage } : {}),
    }));
    const options = {
        preserveScroll: true,
        onSuccess: () => emit('update:open', false),
    };
    if (props.lead) form.patch(update.url(props.lead.id), options);
    else form.post(store.url(), options);
}
const fields = [
    { key: 'name', label: 'Business name', type: 'text', required: true },
    { key: 'phone', label: 'Phone', type: 'tel' },
    { key: 'email', label: 'Email', type: 'email' },
    { key: 'category', label: 'Category', type: 'text' },
    { key: 'website', label: 'Website', type: 'url' },
    { key: 'maps_url', label: 'Maps URL', type: 'url' },
    {
        key: 'rating',
        label: 'Rating (0–5)',
        type: 'number',
        min: 0,
        max: 5,
        step: '0.1',
    },
    {
        key: 'review_count',
        label: 'Review count',
        type: 'number',
        min: 0,
        step: '1',
    },
] as const;
</script>

<template>
    <Drawer
        :open="open"
        @update:open="if (!form.processing) emit('update:open', $event);"
    >
        <DrawerContent
            class="max-h-[92vh] overflow-y-auto md:inset-x-auto md:right-2 md:left-64"
        >
            <DrawerHeader class="border-b px-6 py-4">
                <div class="flex items-center gap-3">
                    <div
                        class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary ring-1 ring-primary/20"
                    >
                        <Building2 class="size-5" />
                    </div>
                    <div>
                        <DrawerTitle>{{
                            lead ? 'Edit lead' : 'Create lead'
                        }}</DrawerTitle>
                        <DrawerDescription>{{
                            lead
                                ? 'Update business and contact details. Manage assignment and follow-ups from the lead details.'
                                : 'Add a business contact manually. Only the business name is required.'
                        }}</DrawerDescription>
                    </div>
                </div>
            </DrawerHeader>
            <form class="space-y-4 p-6" @submit.prevent="submit">
                <div
                    class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <div
                        v-for="field in fields"
                        :key="field.key"
                        class="min-w-0 space-y-1.5"
                    >
                        <Label :for="'lead-' + field.key"
                            >{{ field.label
                            }}<span
                                v-if="'required' in field && field.required"
                                class="text-destructive"
                            >
                                *</span
                            ></Label
                        >
                        <Input
                            :id="'lead-' + field.key"
                            v-model="form[field.key]"
                            :type="field.type"
                            :required="
                                !!('required' in field && field.required)
                            "
                            :min="'min' in field ? field.min : undefined"
                            :max="'max' in field ? field.max : undefined"
                            :step="'step' in field ? field.step : undefined"
                            :disabled="form.processing"
                        />
                        <InputError :message="form.errors[field.key]" />
                    </div>
                    <div class="space-y-1.5 sm:col-span-2">
                        <Label for="lead-address">Address</Label>
                        <textarea
                            class="flex min-h-16 w-full rounded-md border bg-background px-3 py-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/50 disabled:opacity-50"
                            id="lead-address"
                            v-model="form.address"
                            :disabled="form.processing"
                            rows="2"
                        ></textarea>
                        <InputError :message="form.errors.address" />
                    </div>
                    <div class="space-y-1.5 sm:col-span-2">
                        <Label for="lead-description">Description</Label>
                        <textarea
                            class="flex min-h-16 w-full rounded-md border bg-background px-3 py-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/50 disabled:opacity-50"
                            id="lead-description"
                            v-model="form.details.description"
                            :disabled="form.processing"
                            rows="2"
                        ></textarea>
                        <InputError
                            :message="form.errors['details.description']"
                        />
                    </div>
                </div>
                <div class="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="form.processing"
                        @click="emit('update:open', false)"
                        >Cancel</Button
                    >
                    <Button type="submit" :disabled="form.processing">{{
                        form.processing
                            ? 'Saving…'
                            : lead
                              ? 'Save changes'
                              : 'Create lead'
                    }}</Button>
                </div>
            </form>
        </DrawerContent>
    </Drawer>
</template>
