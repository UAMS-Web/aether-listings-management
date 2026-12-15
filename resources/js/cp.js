// Control Panel entry point. Components, fieldtypes and Inertia pages register inside the
// booting callback so they run once Statamic has initialized.
import ListingSyncWidget from './components/ListingSyncWidget.vue'
import Activity from './pages/Activity.vue'
import Landing from './pages/Landing.vue'
import Performance from './pages/Performance.vue'
import ReplyTemplates from './pages/ReplyTemplates.vue'
import ReviewHistory from './pages/ReviewHistory.vue'
import Reviews from './pages/Reviews.vue'
import Settings from './pages/Settings.vue'

Statamic.booting(() => {
    Statamic.$components.register('listings-management-sync-widget', ListingSyncWidget)
    Statamic.$inertia.register('listings-management::Landing', Landing)
    Statamic.$inertia.register('listings-management::Settings', Settings)
    Statamic.$inertia.register('listings-management::Activity', Activity)
    Statamic.$inertia.register('listings-management::Performance', Performance)
    Statamic.$inertia.register('listings-management::Reviews', Reviews)
    Statamic.$inertia.register('listings-management::ReplyTemplates', ReplyTemplates)
    Statamic.$inertia.register('listings-management::ReviewHistory', ReviewHistory)
})
