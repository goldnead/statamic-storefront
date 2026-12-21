<script setup>
import { Badge, Card, Header, Listing } from '@statamic/cms/ui';

defineProps({
    setup: String,
    title: String,
    listingUrl: String,
    actionUrl: String,
    filters: Array,
});

const colors = { paid: 'blue', packed: 'yellow', shipped: 'green', cancelled: 'red' };
const date = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
});
</script>

<template>
    <Header :title="title" icon="package-box-crate" />
    <Card v-if="setup">{{ setup }}</Card>
    <Listing
        v-else
        :url="listingUrl"
        :action-url="actionUrl"
        :filters="filters"
        preferences-prefix="storefront.orders"
        sort-column="created_at"
        sort-direction="desc"
        push-query
    >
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
