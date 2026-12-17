import { useState, type FormEvent } from 'react';
import { Button, Input, TitledGreyBox, http, httpErrorToHuman } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import StorageCheck from './StorageCheck';

type Entry = {
    components: string[];
    uuid: string;
    name: string;
    original: string;
    source: string;
    description: string;
    status: string;
    protected: boolean;
    deleted: boolean;
    bytes: number;
    egg: string;
    created_at: string;
    expires_at: string | null;
    operation?: { type: string; stage: string; status: string; target: string | null; error: string | null };
};
type Page = { items: Entry[]; count: number; bytes: number; pages: number; allowDelete: boolean };
const admin = '/api/admin/extensions/server-archives';
const row = 'sar:flex sar:flex-wrap sar:items-center sar:gap-3';
const stack = 'sar:grid sar:gap-4';
const size = (bytes: number) => (bytes / 1048576).toLocaleString(undefined, { maximumFractionDigits: 1 }) + ' MiB';
const field = (name: string, label: string, required = true, value = '', type = 'text') => (
    <label key={name}>
        {label}
        <Input name={name} type={type} required={required} defaultValue={value} />
    </label>
);
const check = (name: string, label: string, on = false) => (
    <label>
        <input type="checkbox" name={name} defaultChecked={on} /> {label}
    </label>
);

export default function Catalog({ source, create }: { source?: string; create: boolean }) {
    const url = (source ? '/api/client/servers/' + source + '/extensions/server-archives' : admin) + '/archives';
    const [search, filter] = useState('');
    const [deleted, showDeleted] = useState(false);
    const [sort, order] = useState('created_at');
    const [page, go] = useState(1);
    const [message, notify] = useState('');
    const [busy, working] = useState(false);
    const [deleting, setDeleting] = useState<string>();
    const [confirmation, setConfirmation] = useState('');
    const [archive, select] = useState<Entry>();
    const [existing, mode] = useState(false);
    const [review, preview] = useState<Record<string, unknown>>();
    const params = { search, deleted: deleted ? 1 : 0, sort, page };
    const query = useQuery({
        queryKey: ['server-archives', url, params],
        queryFn: async () => (await http.get<Page>(url, { params })).data,
        refetchInterval: (q) =>
            q.state.data?.items.some((a) => ['queued', 'running'].includes(a.operation?.status ?? ''))
                ? 5000
                : 30000,
        retry: 1,
    });
    const data = query.data;
    async function act(task: () => Promise<unknown>, success = 'Saved') {
        if (busy) return;
        working(true);
        notify('');
        try {
            await task();
            notify(success);
            setDeleting(undefined);
            setConfirmation('');
            select(undefined);
            preview(undefined);
            await query.refetch();
        } catch (e) {
            notify(httpErrorToHuman(e));
        } finally {
            working(false);
        }
    }
    function submit(event: FormEvent<HTMLFormElement>, kind: string) {
        event.preventDefault();
        const f = new FormData(event.currentTarget);
        const v = Object.fromEntries(f.entries());
        if (kind === 'delete')
            void act(
                () => http.post(admin + '/archive-delete', v),
                'Archive and deletion queued. Inspect the operation before leaving.',
            );
        if (kind === 'create')
            void act(
                () =>
                    http.post(url, {
                        ...v,
                        databases: f.has('databases'),
                        stop: f.has('stop'),
                        restart: f.has('restart'),
                        protected: f.has('protected'),
                        ignore: String(v.ignore || '')
                            .split(',')
                            .map((x) => x.trim())
                            .filter(Boolean),
                    }),
                'Capture queued',
            );
        if (kind === 'policy') void act(() => http.post(admin + '/policies', { ...v, enabled: f.has('enabled') }));
        if (kind === 'restore') {
            const input: Record<string, unknown> = Object.fromEntries(
                Object.entries(v).filter(([, value]) => value !== ''),
            );
            if (v.allocation_additional)
                input.allocation_additional = String(v.allocation_additional).split(',').map(Number);
            if (f.has('schedules')) input.schedules = true;
            preview(input);
        }
    }
    return (
        <div className={stack}>
            <h1 className="sar:text-2xl sar:font-semibold">Server Archives</h1>
            <p>
                Encrypted local files and configuration. Database contents require explicit administrator
                selection. External mounts are excluded.
            </p>
            {create && (
                <TitledGreyBox title="Create archive">
                    <form className={stack} onSubmit={(e) => submit(e, 'create')}>
                        <div className={row}>
                            {!source && field('source', 'Server UUID')}
                            {field('name', 'Archive name')}
                            {field('description', 'Description', false)}
                            {field('ignore', 'Exclude patterns, comma separated', false)}
                            {field('days', 'Expiry in days (0 keeps indefinitely)', true, '0', 'number')}
                        </div>
                        <div className={row}>
                            {check('stop', 'Stop first')}
                            {check('restart', 'Restart if stopped by capture', true)}
                            {!source && check('databases', 'Include database dumps (experimental)')}
                            {check('protected', 'Protect from expiry', true)}
                            <Button type="submit" disabled={busy}>
                                Queue archive
                            </Button>
                        </div>
                        <small>
                            Requires a free native backup slot. Live files may change during capture. Check power
                            after failures.
                        </small>
                    </form>
                </TitledGreyBox>
            )}
            {!source && (
                <details>
                    <summary>Scheduled captures and local storage</summary>
                    <StorageCheck />
                    <form
                        className={row}
                        onSubmit={(e) => {
                            e.preventDefault();
                            const file = new FormData(e.currentTarget);
                            void act(
                                () =>
                                    http.post(admin + '/import', file, {
                                        headers: { 'Content-Type': 'multipart/form-data' },
                                    }),
                                'Archive imported',
                            );
                        }}
                    >
                        <label>
                            Encrypted .sar file (128 MiB maximum, same archive key)
                            <input type="file" required name="archive" accept=".sar" />
                        </label>
                        <Button type="submit" disabled={busy}>
                            Import
                        </Button>
                    </form>
                    <form className={stack} onSubmit={(e) => submit(e, 'policy')}>
                        <div className={row}>
                            {field('source', 'Server UUID')}
                            {field('cron', 'Panel cron', true, '0 3 * * *')}
                            {field('keep', 'Keep last (0 unlimited)', true, '0', 'number')}
                            {field('days', 'Maximum days (0 unlimited)', true, '0', 'number')}
                        </div>
                        <p>
                            Schedules create unprotected live captures. Expired archives remain on disk in
                            quarantine.
                        </p>
                        <div className={row}>
                            {check('enabled', 'Enable schedule')}
                            <Button type="submit" disabled={busy}>
                                Save schedule
                            </Button>
                        </div>
                    </form>
                </details>
            )}
            {!source && data?.allowDelete && (
                <details>
                    <summary>Archive &amp; Delete</summary>
                    <form className={stack} onSubmit={(e) => submit(e, 'delete')}>
                        <p>
                            This permanently deletes the stopped server after a verified, protected capture. Block
                            external writers first. Managed databases, mounts, transfers and active schedules
                            prevent deletion. Failure can leave the server stopped.
                        </p>
                        {field('source', 'Server UUID')}
                        {field('confirm', 'Type DELETE followed by a space and the server UUID')}
                        <Button type="submit" disabled={busy}>
                            Archive and permanently delete
                        </Button>
                    </form>
                </details>
            )}
            {archive && (
                <TitledGreyBox title={'Restore ' + archive.name}>
                    <p>
                        Only files are written on existing servers. The destination must be empty with no active
                        schedules. New servers use archived startup, image, limits and variables. Resolve
                        credentials, databases, schedules and access manually before starting.
                    </p>
                    {!review ? (
                        <form className={stack} onSubmit={(e) => submit(e, 'restore')}>
                            <label>
                                <input
                                    type="checkbox"
                                    checked={existing}
                                    onChange={(e) => mode(e.target.checked)}
                                />{' '}
                                Existing server
                            </label>
                            <div className={row}>
                                {existing ? (
                                    field('target', 'Destination UUID')
                                ) : (
                                    <>
                                        {['owner_id', 'egg_id', 'node_id', 'allocation_id'].map((n) =>
                                            field(n, n.replace('_', ' '), true, '', 'number'),
                                        )}
                                        {field('allocation_additional', 'Additional allocation IDs', false)}
                                        {field('name', 'New name', false)}
                                        {check('schedules', 'Restore schedules disabled', true)}
                                        {field(
                                            'database_host_id',
                                            'Optional database host ID for SQL import',
                                            false,
                                            '',
                                            'number',
                                        )}
                                        {field('database_remote', 'Allowed database client address', false)}
                                        <p>
                                            Only import SQL from a trusted source. Database names, users and
                                            passwords change. Update the application before starting.
                                        </p>
                                        {field('image', 'Image override', false)}
                                        {['memory', 'cpu', 'disk'].map((n) => field(n, n, false, '', 'number'))}
                                    </>
                                )}
                            </div>
                            <Button type="submit">Review destination</Button>
                        </form>
                    ) : (
                        <div className={stack}>
                            {Object.entries(review).map(([k, v]) => (
                                <p key={k}>
                                    {k} · {String(v)}
                                </p>
                            ))}
                            <p>
                                Verify the owner and egg. The server will remain stopped. Interrupted writes may
                                leave partial files.
                            </p>
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    const confirm = new FormData(e.currentTarget).get('confirm');
                                    void act(
                                        () =>
                                            http.post(url + '/' + archive.uuid + '/restore', {
                                                ...review,
                                                confirm,
                                            }),
                                        'Restore queued',
                                    );
                                }}
                            >
                                {field('confirm', 'Type ' + (review.target || archive.uuid) + ' to confirm')}
                                <Button type="submit" disabled={busy}>
                                    Confirm restore
                                </Button>
                            </form>
                        </div>
                    )}
                    <Button
                        onClick={() => {
                            select(undefined);
                            preview(undefined);
                        }}
                    >
                        Cancel
                    </Button>
                </TitledGreyBox>
            )}
            {message && <p role="status">{message}</p>}
            <div className={row}>
                <Input
                    aria-label="Search"
                    placeholder="Search archive, server or UUID"
                    value={search}
                    onChange={(e) => {
                        filter(e.target.value);
                        go(1);
                    }}
                />
                {!source && (
                    <label>
                        <input
                            type="checkbox"
                            checked={deleted}
                            onChange={(e) => {
                                showDeleted(e.target.checked);
                                go(1);
                            }}
                        />{' '}
                        Deleted servers only
                    </label>
                )}
                <Button onClick={() => order(sort === 'bytes' ? 'created_at' : 'bytes')}>
                    Sort by {sort === 'bytes' ? 'date' : 'size'}
                </Button>
                <Button onClick={() => void query.refetch()}>Refresh</Button>
            </div>
            {query.isError && <p role="alert">{httpErrorToHuman(query.error)}</p>}
            {query.isLoading && <p>Loading archives…</p>}
            {data && (
                <>
                    <p>
                        {data.count} archives · {size(data.bytes)}
                    </p>
                    {data.items.map((a) => (
                        <TitledGreyBox key={a.uuid} title={a.name}>
                            <div className={stack}>
                                <p>
                                    {a.original} {a.deleted ? '(deleted)' : ''} · {a.egg} ·{' '}
                                    {new Date(a.created_at).toLocaleString()} · {size(a.bytes)} · {a.status}
                                </p>
                                <p>
                                    {a.protected
                                        ? 'Protected'
                                        : a.expires_at
                                          ? 'Expires ' + new Date(a.expires_at).toLocaleDateString()
                                          : 'Indefinite'}
                                </p>
                                {a.operation && (
                                    <p>
                                        {a.operation.type} · {a.operation.status} · {a.operation.stage}{' '}
                                        {a.operation.error} {a.operation.type === 'restore' && a.operation.target}
                                    </p>
                                )}
                                <details>
                                    <summary>Details</summary>
                                    <p>{a.components.join(', ')}</p>
                                    <p>{a.description}</p>
                                    <p>Archive {a.uuid}</p>
                                    <p>Source {a.source}</p>
                                </details>
                                {!source && a.status === 'complete' && (
                                    <div className={row}>
                                        <a href={'/extensions/server-archives/download/' + a.uuid}>
                                            Download encrypted archive
                                        </a>
                                        <Button
                                            onClick={() => {
                                                select(a);
                                                preview(undefined);
                                                window.scrollTo(0, 0);
                                            }}
                                        >
                                            Restore
                                        </Button>
                                        <Button
                                            disabled={busy}
                                            onClick={() =>
                                                void act(() =>
                                                    http.patch(url + '/' + a.uuid, { protected: !a.protected }),
                                                )
                                            }
                                        >
                                            {a.protected ? 'Unprotect' : 'Protect'}
                                        </Button>
                                        <Button
                                            onClick={() => {
                                                const name = window.prompt('Archive name', a.name);
                                                if (name) void act(() => http.patch(url + '/' + a.uuid, { name }));
                                            }}
                                        >
                                            Rename
                                        </Button>
                                        {!a.protected && (
                                            <Button
                                                disabled={busy}
                                                onClick={() => {
                                                    const confirm = window.prompt(
                                                        'Move to quarantine by typing ' + a.uuid,
                                                    );
                                                    if (confirm === a.uuid)
                                                        void act(() =>
                                                            http.post(url + '/' + a.uuid + '/retire', { confirm }),
                                                        );
                                                }}
                                            >
                                                Quarantine
                                            </Button>
                                        )}
                                    </div>
                                )}
                                {!source && a.status === 'failed' && a.protected && (
                                    <Button
                                        disabled={busy}
                                        onClick={() =>
                                            void act(() => http.patch(url + '/' + a.uuid, { protected: false }))
                                        }
                                    >
                                        Unprotect
                                    </Button>
                                )}
                                {!source &&
                                    !a.protected &&
                                    ['complete', 'expired', 'failed', 'deleting'].includes(a.status) &&
                                    !['queued', 'running'].includes(a.operation?.status ?? '') &&
                                    (deleting === a.uuid ? (
                                        <form
                                            className={stack}
                                            onSubmit={(event) => {
                                                event.preventDefault();
                                                if (confirmation !== a.uuid) return;
                                                void act(async () => {
                                                    await http.delete(url + '/' + a.uuid, {
                                                        data: { confirm: confirmation },
                                                    });
                                                    if (data.items.length === 1 && page > 1) go(page - 1);
                                                }, 'Archive permanently deleted.');
                                            }}
                                        >
                                            <p>
                                                This permanently removes the local files and operation history for{' '}
                                                <strong>{a.name}</strong>. The source server and its native backups
                                                stay intact. This cannot be undone.
                                            </p>
                                            <label>
                                                Type the archive UUID <code>{a.uuid}</code> to confirm
                                                <Input
                                                    autoComplete="off"
                                                    required
                                                    value={confirmation}
                                                    onChange={(event) => setConfirmation(event.target.value)}
                                                />
                                            </label>
                                            <div className={row}>
                                                <Button
                                                    type="button"
                                                    disabled={busy}
                                                    onClick={() => setDeleting(undefined)}
                                                >
                                                    Cancel
                                                </Button>
                                                <Button
                                                    color="red"
                                                    type="submit"
                                                    disabled={busy || confirmation !== a.uuid}
                                                >
                                                    Delete permanently
                                                </Button>
                                            </div>
                                        </form>
                                    ) : (
                                        <Button.Text
                                            color="red"
                                            disabled={busy}
                                            onClick={() => {
                                                setConfirmation('');
                                                setDeleting(a.uuid);
                                            }}
                                        >
                                            {a.status === 'deleting'
                                                ? 'Retry permanent deletion'
                                                : 'Delete permanently'}
                                        </Button.Text>
                                    ))}
                                {!source &&
                                    a.status !== 'deleting' &&
                                    a.operation?.type === 'capture' &&
                                    a.operation.status === 'failed' && (
                                        <Button
                                            disabled={busy}
                                            onClick={() =>
                                                void act(
                                                    () => http.post(url + '/' + a.uuid + '/retry'),
                                                    'Retry queued',
                                                )
                                            }
                                        >
                                            Retry capture
                                        </Button>
                                    )}
                            </div>
                        </TitledGreyBox>
                    ))}
                    <div className={row}>
                        <Button disabled={page <= 1} onClick={() => go(page - 1)}>
                            Previous
                        </Button>
                        {page} / {data.pages}
                        <Button disabled={page >= data.pages} onClick={() => go(page + 1)}>
                            Next
                        </Button>
                    </div>
                </>
            )}
        </div>
    );
}
