import '@fontsource-variable/inter';
import { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider, useMutation, useQuery } from '@tanstack/react-query';
import { ArrowRight, Layers, RotateCw, UserRound, ListPlus, Activity, Check, AtSign } from 'lucide-react';

type Profile = {
    username: string;
    status: 'Queued' | 'Processing' | 'Retrying' | 'Failed' | 'Refreshed' | 'Waiting';
    likes: number | null;
    reason: string | null;
    updated: string;
};
type Submission = { queued: string[]; pending: string[] };

const root = document.getElementById('root')!;
const endpoint = root.dataset.endpoint!;
const client = new QueryClient();
const active = (row: Profile) => ['Queued', 'Processing', 'Retrying'].includes(row.status);
const key = ['refreshes'];

async function request<T>(profiles?: string[]): Promise<T> {
    const response = await fetch(endpoint, {
        method: profiles ? 'POST' : 'GET',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')!.content,
        },
        body: profiles ? JSON.stringify({ profiles }) : undefined,
    });
    if (!response.ok) {
        if (response.status === 422) throw new Error('Check the usernames and links. Use up to 10 OnlyFans profiles.');
        if (response.status === 429) throw new Error('Too many submissions. Try again in a minute.');
        if (response.status === 419) throw new Error('Session expired. Reload the page to continue.');
        throw new Error('Could not reach the queue. Check the service and refresh the list.');
    }
    return response.json();
}

function App() {
    const [input, setInput] = useState('');
    const [message, setMessage] = useState('');
    const watching = useRef(new Set<string>());
    const profiles = input.trim().split(/[\s,]+/).filter(Boolean);
    const query = useQuery({
        queryKey: key,
        queryFn: () => request<Profile[]>(),
        refetchInterval: q => q.state.data?.some(active) ? 2000 : 15000,
        retry: 1,
    });
    const rows = query.data ?? [];
    const enqueue = useMutation({
        mutationFn: (names: string[]) => request<Submission>(names),
        onSuccess: ({ queued, pending }, names) => {
            [...queued, ...pending].forEach(name => watching.current.add(name));
            if (names.length === profiles.length && names.every((name, i) => name === profiles[i])) setInput('');
            setMessage([queued.length && queued.length + ' queued', pending.length && pending.length + ' already pending'].filter(Boolean).join(' · '));
        },
        onSettled: () => client.invalidateQueries({ queryKey: key }),
    });

    useEffect(() => {
        const finished: string[] = [];
        for (const row of query.data ?? []) {
            if (active(row)) watching.current.add(row.username);
            if (['Failed', 'Refreshed'].includes(row.status) && watching.current.delete(row.username)) {
                window.dispatchEvent(new CustomEvent('profile:finished', { detail: row }));
                finished.push('@' + row.username + ' ' + row.status.toLowerCase());
            }
        }
        if (finished.length) setMessage(finished.join(' · '));
    }, [query.data, query.dataUpdatedAt]);

    return <>
        <header className="border-b border-slate-200 bg-white">
            <div className="wrap flex h-17 items-center justify-between">
                <div className="flex items-center gap-2.5 text-lg font-bold tracking-tight">
                    <span className="rounded-xl bg-blue-600 p-2 text-white"><Layers size={21}/></span>
                    FansAPI <span className="ml-1 border-l border-slate-200 pl-3 text-sm font-medium text-slate-500">Workspace</span>
                </div>
                <span className="flex items-center gap-2 text-xs font-medium text-slate-500"><Activity size={16}/> Local</span>
            </div>
        </header>
        <main className="wrap py-10 sm:py-15">
            <h1 className="text-3xl font-semibold tracking-tight sm:text-4xl">Profile queue</h1>
            <p className="mt-2 text-sm text-slate-600 sm:text-base">Fetch OnlyFans profiles and track each refresh as it runs.</p>
            <form className="panel mt-7 p-5 sm:p-6" onSubmit={e => { e.preventDefault(); enqueue.mutate(profiles); }}>
                <label className="mb-3 block text-sm font-semibold" htmlFor="profiles">Usernames or profile links</label>
                <div className="relative">
                    <AtSign className="absolute left-4 top-4 text-slate-400" size={18}/>
                    <textarea id="profiles" className="w-full resize-y rounded-xl border border-slate-300 py-3 pl-11 pr-3 text-[15px] leading-6 outline-blue-500 placeholder:text-slate-400" rows={3}
                        placeholder={'madison420ivy\nhttps://onlyfans.com/username'} value={input}
                        onChange={e => setInput(e.target.value)} disabled={enqueue.isPending}/>
                </div>
                <div className="mt-3 flex flex-wrap items-center justify-between gap-4">
                    <span className="text-xs text-slate-500">Separate with commas or new lines. Up to 10 per batch.</span>
                    <button disabled={!profiles.length || profiles.length > 10 || enqueue.isPending}
                        className="flex items-center gap-3 rounded-xl bg-blue-600 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-60">
                        {enqueue.isPending ? 'Submitting…' : 'Queue profiles'} <ArrowRight size={17}/>
                    </button>
                </div>
                <p className="mt-2 text-xs text-slate-500">Live requests may use FansAPI credits.</p>
                {profiles.length > 10 && <p role="alert">Remove {profiles.length - 10} entries to continue.</p>}
                <div aria-live="polite" className="text-sm font-medium text-blue-700">{enqueue.error?.message ?? message}</div>
            </form>
            <section className="mt-10">
                <div className="mb-4 flex items-center justify-between">
                    <h2 className="flex items-center gap-2 text-lg font-semibold">Recent activity <span className="rounded-lg bg-slate-200/70 px-2 text-xs leading-6">{rows.length}</span></h2>
                    <button className="flex items-center gap-2 text-sm text-slate-600 hover:text-blue-600" onClick={() => query.refetch()}>
                        <RotateCw size={15} className={query.isFetching ? 'animate-spin' : ''}/> Refresh list
                    </button>
                </div>
                <div className="panel divide-y divide-slate-100">
                    {query.error && <p role="alert" className="p-5">{query.error.message}</p>}
                    {query.isPending && <p className="p-5">Loading activity…</p>}
                    {query.isSuccess && !rows.length && <div className="flex flex-col items-center py-10 text-center">
                        <span className="mb-3 rounded-2xl bg-blue-50 p-3 text-blue-600"><ListPlus size={26}/></span>
                        <strong className="text-sm font-semibold">No profiles queued yet</strong>
                        <p className="mt-1 text-sm text-slate-500">Your refresh results will appear here.</p>
                    </div>}
                    {rows.map(row => <article key={row.username} className="flex flex-wrap items-center gap-3 px-4 py-5 sm:px-6">
                        <span className="rounded-full bg-slate-100 p-2 text-slate-500"><UserRound size={19}/></span>
                        <div className="min-w-0 flex-1">
                            <div className="truncate text-sm font-semibold">@{row.username}</div>
                            <div className="text-xs text-slate-500">{new Date(row.updated).toLocaleString()} {row.likes !== null && ' · ' + row.likes.toLocaleString() + ' likes'}</div>
                            {row.reason && <p className="text-xs text-red-700">{row.reason === 'permanent_http_402' ? 'Check FansAPI credits (402)' : row.reason.replaceAll('_', ' ')}</p>}
                        </div>
                        <span className={'badge ' + row.status}>{row.status === 'Refreshed' && <Check size={14}/>}{row.status}</span>
                        {!active(row) && <button className="text-sm font-medium text-blue-700" disabled={enqueue.isPending} onClick={() => enqueue.mutate([row.username])}>{row.status === 'Failed' ? 'Retry' : 'Run again'}</button>}
                    </article>)}
                </div>
            </section>
        </main>
    </>;
}
createRoot(root).render(<QueryClientProvider client={client}><App/></QueryClientProvider>);
