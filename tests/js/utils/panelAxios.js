// Axios stand-in for the panel specs: every call goes to the object the test
// installed on globalThis, and every call is recorded by that object.
const api = () => globalThis.__panelAxios ?? {}

export default {
	get: (...args) => api().get(...args),
	post: (...args) => api().post(...args),
	delete: (...args) => api().delete(...args),
	put: (...args) => api().put(...args),
}
