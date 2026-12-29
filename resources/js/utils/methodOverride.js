/**
 * Some web hosts answer PUT, PATCH and DELETE with their own 403 page before Laravel sees the
 * request. Send those as POST with X-HTTP-Method-Override: Laravel routes them exactly as the
 * original method, so the routes, body, query and validation stay the same.
 */
const OVERRIDDEN = ['put', 'patch', 'delete'];

export function installMethodOverride(instance) {
    instance.interceptors.request.use((config) => {
        const method = String(config.method || 'get').toLowerCase();
        if (OVERRIDDEN.includes(method)) {
            config.headers.set('X-HTTP-Method-Override', method.toUpperCase());
            config.method = 'post';
        }
        return config;
    });
}
