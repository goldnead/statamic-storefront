<script setup>
import { computed, ref } from 'vue';
import { Badge, Button, Card, DropdownItem, Header, Listing } from '@statamic/cms/ui';

const props = defineProps({
    deliveryNote: String,
    packingList: String,
    allPaid: String,
    packingListUrl: String,
    setup: String,
    title: String,
    listingUrl: String,
    actionUrl: String,
    filters: Array,
});

const selections = ref([]);
const selectedUrl = computed(() => {
    const url = new URL(props.packingListUrl, window.location.href);
    selections.value.forEach(id => url.searchParams.append('ids[]', id));
    return url.href;
});

const colors = { paid: 'blue', packed: 'yellow', shipped: 'green', cancelled: 'red' };
const date = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
});
</script>

<template>
    <Header :title="title" icon="package-box-crate">
        <template v-if="!setup" #actions>
            <Button :href="packingListUrl" target="_blank">{{ allPaid }}</Button>
            <Button v-if="selections.length" :href="selectedUrl" target="_blank" variant="primary">
                {{ packingList }} ({{ selections.length }})
            </Button>
        </template>
    </Header>
    <Card v-if="setup">{{ setup }}</Card>
    <Listing
        v-else
        v-model:selections="selections"
        :allow-select-all-matching="false"
        :url="listingUrl"
        :action-url="actionUrl"
        :filters="filters"
        preferences-prefix="storefront.orders"
        sort-column="created_at"
        sort-direction="desc"
        push-query
    >
        <template #prepended-row-actions="{ row }">
            <DropdownItem :text="deliveryNote" :href="row.deliveryNoteUrl" target="_blank" icon="external-link" />
        </template>
        <template #cell-created_at="{ value }">
            <time :datetime="value">{{ date.format(new Date(value)) }}</time>
        </template>
        <template #cell-status="{ row }">
            <Badge pill :color="colors[row.status]">{{ row.label }}</Badge>
        </template>
        <template #cell-payment="{ row }">
            <a :href="row.paymentUrl">#{{ row.payment }}</a>
        </template>
    </Listing>
</template>
