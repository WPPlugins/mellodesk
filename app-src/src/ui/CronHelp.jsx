import { CopyField } from '.';

/**
 * How to run the background jobs from the server, for sites where WP-Cron is off or lags (MEL-124).
 * `cron` = { url, command } from the server: the secret address and the crontab line that calls it.
 */
export default function CronHelp({ cron }) {
  return (
    <div className="m-cron-help">
      <CopyField label="Cron command (cPanel, hPanel, any Linux server)" value={cron.command} />
      <ol className="m-small">
        <li>
          <strong>cPanel:</strong> Advanced → Cron Jobs → Common settings “Once Per Minute” → paste the command → Add New Cron Job.
        </li>
        <li>
          <strong>Hostinger hPanel:</strong> Advanced → Cron Jobs → Custom → paste the command → Save.
        </li>
        <li>
          <strong>Plesk:</strong> Websites &amp; Domains → Scheduled Tasks → Add Task → “Fetch a URL” → paste the address below → every minute.
        </li>
        <li>
          <strong>No server access:</strong> a free online cron service (for example cron-job.org) can open the address below every minute.
        </li>
      </ol>
      <CopyField label="Secret address" value={cron.url} hint="Keep it private: it only runs Mello’s due jobs, at most once a minute." />
    </div>
  );
}
