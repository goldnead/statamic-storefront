<script setup>
import { getCurrentInstance, ref } from 'vue';
import { Alert, Button, Field, Input, Modal, Switch, Textarea } from '@statamic/cms/ui';

const props = defineProps({ labels: Object });
const emit = defineEmits(['received']);
const http = getCurrentInstance().proxy.$axios;
const open = ref(false);
const busy = ref(false);
const order = ref(null);
const form = ref(null);
const result = ref(null);
const error = ref('');

async function request(action) {
    busy.value = true;
    error.value = '';
    try {
        await action();
    } catch (e) {
        error.value = e.response?.data?.message || (result.value ? props.labels.refund_error : props.labels.error);
    } finally {
        busy.value = false;
    }
}

function show(row) {
    order.value = row;
    form.value = result.value = null;
    open.value = true;
    request(async () => {
        const { data } = await http.get(row.returnUrl);
        form.value = {
            request_key: data.request_key,
            lines: data.lines.map(item => ({ ...item, quantity: 0, resellable: false })),
            note: '',
            refund: true,
        };
    });
}

function receive() {
    request(async () => {
        const { lines, note, refund } = form.value;
        const { data } = await http.post(order.value.returnUrl, {
            request_key: form.value.request_key,
            lines: lines.map(({ payment_item_id, quantity, resellable }) => ({ payment_item_id, quantity, resellable })),
            note,
            refund,
        });
        result.value = data;
        error.value = data.error || '';
        emit('received');
    });
}

function confirm() {
    request(async () => {
        await http.post(order.value.returnUrl + '/confirm', { token: result.value.preview.token });
        result.value = { submitted: true };
    });
}

defineExpose({ show });
</script>

<template>
    <Modal v-model:open="open" :title="labels.action + ' #' + order?.id" :dismissible="!busy" :before-close="() => !busy">
        <div class="space-y-4">
            <template v-if="result">
                <Alert variant="success">{{ result.submitted ? labels.submitted : labels.received }}</Alert>
                <template v-if="result.preview">
                    <p>{{ labels.preview }} <strong>{{ result.preview.amount }}</strong></p>
                    <p>{{ labels.shipping }}</p>
                </template>
            </template>
            <template v-else-if="form">
                <div v-for="line in form.lines" :key="line.payment_item_id" class="space-y-2">
                    <strong>{{ line.name }} ({{ line.sku }})</strong>
                    <Field :label="labels.quantity + ' (' + line.remaining + ' ' + labels.remaining + ')'">
                        <Input v-model="line.quantity" type="number" min="0" :max="line.remaining" :disabled="!line.remaining || busy" />
                    </Field>
                    <Field :label="labels.resellable" inline>
                        <Switch v-model="line.resellable" :disabled="!line.remaining || busy" />
                    </Field>
                </div>
                <Field :label="labels.note"><Textarea v-model="form.note" :disabled="busy" /></Field>
                <Field :label="labels.refund" inline><Switch v-model="form.refund" :disabled="busy" /></Field>
                <p>{{ labels.shipping }}</p>
            </template>
            <Alert v-if="error" variant="error">{{ error }}</Alert>
        </div>
        <template #footer>
            <Button variant="ghost" :disabled="busy" @click="open = false">{{ labels.close }}</Button>
            <Button v-if="result?.preview" variant="primary" :disabled="busy" @click="confirm">{{ labels.confirm }}</Button>
            <Button v-else-if="form && !result" variant="primary" :disabled="busy" @click="receive">{{ labels.receive }}</Button>
        </template>
    </Modal>
</template>
