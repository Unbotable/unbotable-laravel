import { reactive, ref, onMounted } from 'vue'

/**
 * useUnbotable — Vue/Inertia composable.
 *
 * Calls Unbotable.assess() on mount and exposes the hidden fields the Unbotable
 * middleware expects, then folds them into an Inertia form at submit time.
 *
 * Usage:
 *   import { useUnbotable } from '@/unbotable/useUnbotable'
 *
 *   const unbotable = useUnbotable()
 *   const form = useForm({ email: '', password: '', _unbotable_hp: '' })
 *
 *   const submit = async () => {
 *       await unbotable.settled()                 // let assess finish (usually already done)
 *       unbotable.protect(form).post(route('login'))
 *   }
 *
 * Why settled() + protect(): assess runs on mount and normally resolves in
 * well under a second, but awaiting it guarantees the token/PoW are attached
 * before the request serialises. protect() merges the fields via Inertia's
 * form.transform() and returns the form so you can chain .post()/.put().
 *
 * Fail-open: if assess fails or Unbotable is unreachable, we send
 * _unbotable_status=unreachable instead of a token, so the server applies its
 * fail-open policy (local honeypot + timing floor still apply) rather than
 * treating a tokenless submit as a bot. If unbotable.js never loaded, we do the
 * same — better to let real users through than to hard-block on our own bug.
 */
export function useUnbotable(options = {}) {
    const ready = ref(false)
    const verdict = ref(null)

    // The hidden fields the middleware reads. Reactive so transform() always
    // serialises the latest values.
    const fields = reactive({
        _unbotable_token: null,
        _unbotable_pow: null,
        _unbotable_status: null,
    })

    let assessPromise = Promise.resolve()

    onMounted(() => {
        if (typeof window.Unbotable === 'undefined') {
            console.warn('[Unbotable] unbotable.js not loaded — add @unbotableJs to your root layout.')
            fields._unbotable_status = 'unreachable' // fail open rather than block everyone
            ready.value = true
            return
        }

        assessPromise = window.Unbotable
            .assess({ url: options.url || window.UNBOTABLE_URL })
            .then((state) => {
                verdict.value = state.verdict || null

                if (state.unreachable) {
                    fields._unbotable_status = 'unreachable'
                    return
                }

                fields._unbotable_token = state.token || ''
                // Forward the solved proof-of-work so the `challenge` band passes.
                if (state.powSolution) {
                    fields._unbotable_pow = state.powSolution
                }
            })
            .catch(() => {
                // assess() should never reject (it catches internally), but guard
                // anyway: treat as unreachable so the server fails open.
                fields._unbotable_status = 'unreachable'
            })
            .finally(() => {
                ready.value = true
            })
    })

    // Resolves once the in-flight assess has settled (immediately if already done).
    const settled = () => assessPromise

    // Merge the Unbotable fields into an Inertia form's payload and return the form
    // so the caller can chain .post()/.put()/.submit().
    const protect = (form) => form.transform((data) => ({ ...data, ...fields }))

    return { fields, ready, verdict, settled, protect }
}
