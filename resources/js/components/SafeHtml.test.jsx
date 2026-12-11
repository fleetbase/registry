import { render } from '@testing-library/react';
import { SafeHtml } from './Ui';

describe('SafeHtml', () => {
    it('keeps the allow-list and drops script, handlers and unsafe links', () => {
        const { container } = render(
            <SafeHtml html={'<p class="x" onclick="alert(1)">Hi <a href="https://example.test">docs</a> <a href="javascript:alert(1)">bad</a></p><img src=x onerror="alert(2)"><script>alert(3)</script><table><tr><td colspan="2">cell</td></tr></table>'} />,
        );
        const html = container.innerHTML;

        expect(html).toContain('<a href="https://example.test">docs</a>');
        expect(html).toContain('<td colspan="2">cell</td>');
        expect(html).not.toMatch(/onclick|onerror|<img|<script|javascript:|class="x"/);
    });
});
