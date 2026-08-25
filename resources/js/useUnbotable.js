import { reactive, ref } from 'vue'

/**
 * useUnbotable — Vue/Inertia composable.
 *
 * Runs Unbotable.assess() at SUBMIT time (lazily, the first time settled() is
 * awaited), then folds the resulting fields into an Inertia form.
 *
 *   import { useUnbotable } from '@unbotable/useUnbotable'
 *
 *   const unbotable = useUnbotable()
 *   const form = useForm({ email: '', password: '', _unbotable_hp: '' })
 *
 *   const submit = async () => {
 *       await unbotable.settled()
 *       unbotable.protect(form).post(route('login'))
 *   }
 *
 * Why assess at submit and not on mount: the behavioral signals only mean
 * anything once the human has actually filled the form in. Assessing on mount
 * snapshots an empty page, so every real person looks like a no-interaction
 * instant submit. The listeners in unbotable.js attach at page load either way
 * — only the snapshot moves.
 *
 * On failure we simply send no token. The server then establishes for itself
 * whether the service is reachable and applies its outage policy. We do NOT
 * send a "the service was unreachable" flag any more: that was a field the
 * browser controlled, and posting it was enough to bypass the entire system.
 */
export function useUnbotable(options = {}) {
    const ready = ref(false)
    const verdict = ref(null)

    const fields = reactive({
        _unbotable_token: null,
        _unbotable_challenge: null,
        // The signed render timestamp, published by @unbotableTimestampMeta in
        // the layout. An Inertia form serialises its own data and never sees a
        // hidden input, so without this an SPA has no timing floor at all.
        _unbotable_ts: readTimestamp(),
    })

    let assessPromise = null

    const runAssess = () => {
        if (typeof window.Unbotable === 'undefined') {
            console.warn('[Unbotable] unbotable.js not loaded — add @unbotableJs to your root layout.')
            ready.value = true
            return Promise.resolve()
        }

        return window.Unbotable
            .assess({ url: options.url || window.UNBOTABLE_URL, site: options.site })
            .then((state) => {
                verdict.value = state.verdict
                fields._unbotable_token = state.token || null

                if (state.challenge && state.challenge.nonce) {
                    fields._unbotable_challenge = state.challenge.nonce
                }
            })
            .catch(() => {
                // Leave the token null. The server decides what that means.
            })
            .finally(() => {
                ready.value = true
            })
    }

    /** Assesses on first call; resolves immediately on every call after. */
    const settled = () => (assessPromise ??= runAssess())

    const protect = (form) => {
        form.transform((data) => ({ ...data, ...fields }))

        return form
    }

    return { fields, ready, verdict, settled, protect }
}

function readTimestamp() {
    if (typeof document === 'undefined') {
        return null
    }

    const meta = document.querySelector('meta[name="unbotable-ts"]')

    return meta ? meta.getAttribute('content') : null
}
