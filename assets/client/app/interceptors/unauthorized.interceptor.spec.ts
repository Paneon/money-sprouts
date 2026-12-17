import { TestBed } from '@angular/core/testing';
import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { unauthorizedInterceptor } from './unauthorized.interceptor';

describe('unauthorizedInterceptor', () => {
    let http: HttpClient;
    let controller: HttpTestingController;
    let assign: jest.Mock;

    beforeEach(() => {
        assign = jest.fn();
        Object.defineProperty(window, 'location', { value: { assign }, writable: true });
        TestBed.configureTestingModule({
            providers: [
                provideHttpClient(withInterceptors([unauthorizedInterceptor])),
                provideHttpClientTesting(),
            ],
        });
        http = TestBed.inject(HttpClient);
        controller = TestBed.inject(HttpTestingController);
    });

    afterEach(() => controller.verify());

    it('redirects to the login page on 401', () => {
        http.get('/api/accounts.json').subscribe({ error: () => undefined });
        controller.expectOne('/api/accounts.json').flush({}, { status: 401, statusText: 'Unauthorized' });

        expect(assign).toHaveBeenCalledWith('/login');
    });

    it('leaves other errors alone', () => {
        http.get('/api/accounts/2.json').subscribe({ error: () => undefined });
        controller.expectOne('/api/accounts/2.json').flush({}, { status: 404, statusText: 'Not Found' });

        expect(assign).not.toHaveBeenCalled();
    });
});
