import Orders from './Orders.vue';

Statamic.booting(() => {
    Statamic.$inertia.register('storefront::Orders', Orders);
});
