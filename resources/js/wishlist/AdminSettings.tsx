import { useEffect, useMemo, useState } from 'react';

import { api } from '@/api/client';
import type { DeploymentSettings } from '@/api/types';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';

import { PageError, PageLoading } from './PageState';
import { errorText } from './Sheet';

const STATUS_LABEL = { on: 'On', off: 'Off', partial: 'Partly on' } as const;

/**
 * The deployment's settings for a provider administrator (`admin.settings.get`). Secrets are never
 * sent: a hidden setting arrives as "set" with no value.
 */
export function AdminSettings() {
  const [report, setReport] = useState<DeploymentSettings | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [filter, setFilter] = useState('');

  useEffect(() => {
    api.getAdminSettings().then(setReport, (e: unknown) => setError(errorText(e)));
  }, []);

  const settings = useMemo(() => {
    const needle = filter.trim().toUpperCase();
    return (report?.settings ?? []).filter((s) => needle === '' || s.key.includes(needle));
  }, [report, filter]);

  if (error) return <PageError message={error} />;
  if (!report) return <PageLoading />;

  const { runtime, release } = report;

  return (
    <div className='flex flex-col gap-6'>
      <section aria-labelledby='admin-runtime' className='rounded-2xl border bg-card p-5 text-card-foreground'>
        <h2 id='admin-runtime' className='mt-0 text-xl font-semibold'>
          Deployment
        </h2>
        <dl className='m-0 grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1 text-[15px]'>
          <dt className='text-muted-foreground'>Release</dt>
          <dd className='m-0 font-mono text-sm'>
            {release ? `${release.commit?.slice(0, 12) ?? '?'} · ${release.created_at ?? ''}` : 'No release marker (not a deploy)'}
          </dd>
          <dt className='text-muted-foreground'>Environment</dt>
          <dd className='m-0'>
            {runtime.environment}
            {runtime.debug ? ' · debug on' : ''}
          </dd>
          <dt className='text-muted-foreground'>PHP / Laravel</dt>
          <dd className='m-0'>
            {runtime.php} / {runtime.laravel}
          </dd>
          <dt className='text-muted-foreground'>Configuration</dt>
          <dd className='m-0'>
            {runtime.config_cached ? 'Cached: after editing .env, run php artisan config:cache' : 'Read from .env on each request'}
          </dd>
        </dl>
      </section>

      <section aria-labelledby='admin-features' className='rounded-2xl border bg-card p-5 text-card-foreground'>
        <h2 id='admin-features' className='mt-0 text-xl font-semibold'>
          Features
        </h2>
        <ul className='m-0 flex list-none flex-col gap-3 p-0'>
          {report.features.map((feature) => (
            <li key={feature.name} className='flex flex-col gap-1'>
              <span className='flex items-center gap-2 font-medium'>
                {feature.name}
                <Badge variant={feature.status === 'on' ? 'default' : feature.status === 'partial' ? 'secondary' : 'outline'}>
                  {STATUS_LABEL[feature.status]}
                </Badge>
              </span>
              <span className='text-sm text-muted-foreground'>{feature.detail}</span>
            </li>
          ))}
        </ul>
      </section>

      <section aria-labelledby='admin-env' className='rounded-2xl border bg-card p-5 text-card-foreground'>
        <h2 id='admin-env' className='mt-0 text-xl font-semibold'>
          Environment settings
        </h2>
        <p className='mt-0 text-sm text-muted-foreground'>
          {runtime.env_file ? 'From the deployment’s .env file.' : 'The .env file could not be read.'} Keys, secrets, passwords and
          tokens are never shown, only whether they are set.
        </p>
        <Input
          aria-label='Filter settings'
          placeholder='Filter, e.g. MAIL'
          value={filter}
          onChange={(e) => setFilter(e.target.value)}
          className='mb-3 max-w-xs'
        />
        <table className='w-full border-collapse text-sm'>
          <thead>
            <tr className='border-b text-left text-muted-foreground'>
              <th className='py-2 pr-4 font-medium'>Setting</th>
              <th className='py-2 font-medium'>Value</th>
            </tr>
          </thead>
          <tbody>
            {settings.map((s) => (
              <tr key={s.key} className='border-b last:border-0'>
                <td className='py-2 pr-4 align-top font-mono'>{s.key}</td>
                <td className='py-2 align-top break-all'>
                  {!s.set ? (
                    <span className='text-muted-foreground'>Not set</span>
                  ) : s.hidden ? (
                    <span className='italic'>Set (hidden)</span>
                  ) : (
                    <span className='font-mono'>{s.value}</span>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </div>
  );
}
