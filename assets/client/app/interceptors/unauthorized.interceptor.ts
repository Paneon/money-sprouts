import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { catchError, throwError } from 'rxjs';

export const LOGIN_URL = '/login';

/**
 * Sends the browser to the login page when the API reports a missing or expired session.
 */
export const unauthorizedInterceptor: HttpInterceptorFn = (req, next) =>
    next(req).pipe(
        catchError((error: unknown) => {
            if (error instanceof HttpErrorResponse && error.status === 401) {
                window.location.assign(LOGIN_URL);
            }
            return throwError(() => error);
        })
    );
