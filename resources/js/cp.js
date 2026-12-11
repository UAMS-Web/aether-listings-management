// Control Panel entry point. Components, fieldtypes and Inertia pages register inside the
// booting callback so they run once Statamic has initialized.
import Activity from './pages/Activity.vue'
import Settings from './pages/Settings.vue'

Statamic.booting(() => {
    Statamic.$inertia.register('listings-management::Settings', Settings)
    Statamic.$inertia.register('listings-management::Activity', Activity)
})
