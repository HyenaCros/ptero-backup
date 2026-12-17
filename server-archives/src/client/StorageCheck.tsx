import { useMutation } from '@tanstack/react-query';
import { Button, http, httpErrorToHuman } from '@pterodactyl/sdk';

type Report = {
    root: string;
    resolved: string | null;
    mode: string | null;
    owner_uid: number | null;
    owner_gid: number | null;
    process_uid: number | null;
    process_gid: number | null;
    readable: boolean | null;
    writable: boolean | null;
    traversable: boolean | null;
    free: number | null;
    probe: boolean | null;
    key_valid: boolean;
    errors: string[];
};

const status = (value: boolean | null) => (value === null ? 'Unknown' : value ? 'Yes' : 'No');
const ids = (uid: number | null, gid: number | null) =>
    uid === null && gid === null ? 'Unavailable' : (uid ?? '?') + '/' + (gid ?? '?');

export default function StorageCheck() {
    const test = useMutation({
        mutationFn: async () => (await http.post<Report>('/api/admin/extensions/server-archives/storage')).data,
        retry: false,
    });
    const report = test.data;
    return (
        <section className="sar:grid sar:gap-3 sar:my-4" aria-label="Archive directory diagnostics">
            <div>
                <Button type="button" disabled={test.isPending} onClick={() => test.mutate()}>
                    {test.isPending ? 'Testing…' : 'Test storage'}
                </Button>
            </div>
            {test.isError && <p role="alert">{httpErrorToHuman(test.error)}</p>}
            {report && (
                <div role="status" className="sar:grid sar:gap-2 sar:break-words">
                    <strong>
                        {report.errors.length ? 'Storage needs attention' : 'Panel storage checks passed'}
                    </strong>
                    {report.errors.map((error) => (
                        <p key={error}>{error}</p>
                    ))}
                    <dl className="sar:grid sar:grid-cols-2 sar:gap-2">
                        <dt>Saved directory</dt>
                        <dd>{report.root}</dd>
                        <dt>Resolved path</dt>
                        <dd>{report.resolved ?? 'Unavailable'}</dd>
                        <dt>Directory mode</dt>
                        <dd>{report.mode ?? 'Unavailable'}</dd>
                        <dt>Owner UID/GID</dt>
                        <dd>{ids(report.owner_uid, report.owner_gid)}</dd>
                        <dt>Panel PHP UID/GID</dt>
                        <dd>{ids(report.process_uid, report.process_gid)}</dd>
                        <dt>Read / write / traverse</dt>
                        <dd>{[report.readable, report.writable, report.traversable].map(status).join(' / ')}</dd>
                        <dt>Free space</dt>
                        <dd>
                            {report.free === null
                                ? 'Unknown'
                                : (report.free / 1048576).toLocaleString(undefined, { maximumFractionDigits: 1 }) +
                                  ' MiB'}
                        </dd>
                        <dt>Temporary file test</dt>
                        <dd>{report.probe === null ? 'Skipped' : report.probe ? 'Passed' : 'Failed'}</dd>
                        <dt>Encryption key format</dt>
                        <dd>{report.key_valid ? 'Valid' : 'Missing or invalid'}</dd>
                    </dl>
                    <small>
                        To compare a queue worker, run <code>php artisan server-archives:check-storage</code> as
                        its worker user.
                    </small>
                </div>
            )}
        </section>
    );
}
