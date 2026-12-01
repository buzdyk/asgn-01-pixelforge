import { describe, expect, it } from 'vite-plus/test';
import { store } from '@/routes/login';

// Login.vue binds store.form() to its <Form>. Behind Laravel Cloud's edge the page is https; a
// relative action resolves against it, so the form posts over https (ADR 0001).
describe('the login form', () => {
    it('posts to a relative path', () => {
        expect(store.form()).toEqual({ action: '/login', method: 'post' });
    });
});
