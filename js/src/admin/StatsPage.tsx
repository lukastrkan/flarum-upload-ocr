import app from 'flarum/admin/app';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import Button from 'flarum/common/components/Button';
import Alert from 'flarum/common/components/Alert';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import type Mithril from 'mithril';

type Failure = { fileId: number; name: string; attempts: number; givenUp: boolean; error: string; at: string | null };

type Stats = {
  ocr: {
    configured: boolean;
    model: string;
    timeout: number;
    maxPages: number;
    ollama: { reachable: boolean; modelPulled: boolean | null; error: string | null } | null;
    files: { eligible: number; done: number; pending: number; retrying: number; givenUp: number };
    ocrPages: number;
    secondsPerPage: number | null;
    slowestSecondsPerPage: number | null;
    lastExtractedAt: string | null;
    failures: Failure[];
  };
  search: {
    engine: 'manticore' | 'database';
    manticore: { reachable: boolean; posts: number | null; attachments: number | null; error: string | null } | null;
    lastRebuildAt: string | null;
  };
  scheduler: { lastRunAt: string | null };
};

const t = (key: string, params: Record<string, unknown> = {}) => app.translator.trans(`lukastrkan-upload-ocr.admin.stats.${key}`, params);

const ago = (iso: string | null) => (iso ? dayjs(iso).fromNow() : t('never'));

const num = (n: number | null) => (n === null ? '–' : n.toLocaleString());

/** A slow page close to OCR_TIMEOUT would fail; suggest headroom on the slowest page seen so far. */
const SAFETY_FACTOR = 2;

/** The scheduler runs every minute; anything older means it is not running. */
const SCHEDULER_STALE_MINUTES = 5;

export default class StatsPage extends ExtensionPage {
  stats: Stats | null = null;
  loading = false;
  retrying = false;

  oninit(vnode: Mithril.Vnode<any, this>) {
    super.oninit(vnode);
    this.load();
  }

  load() {
    this.loading = true;
    app
      .request<Stats>({ method: 'GET', url: app.forum.attribute('apiUrl') + '/upload-ocr/stats' })
      .then((stats) => (this.stats = stats))
      .finally(() => {
        this.loading = false;
        m.redraw();
      });
  }

  retry() {
    this.retrying = true;
    app
      .request<{ reset: number }>({ method: 'POST', url: app.forum.attribute('apiUrl') + '/upload-ocr/retry' })
      .then(({ reset }) => {
        app.alerts.show({ type: 'success' }, t('retry_done', { count: reset }));
        this.load();
      })
      .finally(() => {
        this.retrying = false;
        m.redraw();
      });
  }

  content() {
    const s = this.stats;

    return (
      <div className="UploadOcrStats">
        <div className="container">
          <div className="UploadOcrStats-toolbar">
            <Button className="Button" icon="fas fa-sync" loading={this.loading} onclick={() => this.load()}>
              {t('refresh')}
            </Button>
          </div>

          {!s ? <LoadingIndicator /> : [this.schedulerWarning(s), this.ocr(s), this.search(s)]}
        </div>
      </div>
    );
  }

  schedulerWarning(s: Stats) {
    const last = s.scheduler.lastRunAt;
    if (last && dayjs().diff(dayjs(last), 'minute') < SCHEDULER_STALE_MINUTES) return null;

    return (
      <Alert type="warning" dismissible={false}>
        {last ? t('scheduler_stale', { ago: ago(last) }) : t('scheduler_never')}
      </Alert>
    );
  }

  ocr(s: Stats) {
    const o = s.ocr;

    if (!o.configured) {
      return (
        <section className="UploadOcrStats-section">
          <h3>{t('ocr_title')}</h3>
          <p className="helpText">{t('ocr_not_configured')}</p>
        </section>
      );
    }

    const recommended = o.slowestSecondsPerPage === null ? null : Math.ceil((o.slowestSecondsPerPage * SAFETY_FACTOR) / 60) * 60;

    return (
      <section className="UploadOcrStats-section">
        <h3>{t('ocr_title')}</h3>

        <p>
          {this.status(!!o.ollama?.reachable, t('ollama'))} {o.model}{' '}
          {o.ollama?.reachable && !o.ollama.modelPulled && <span className="helpText">{t('model_not_pulled')}</span>}
          {o.ollama?.error && <code className="UploadOcrStats-error">{o.ollama.error}</code>}
        </p>

        <div className="UploadOcrStats-grid">
          {this.tile(t('files_done'), num(o.files.done), `/ ${num(o.files.eligible)}`)}
          {this.tile(t('files_pending'), num(o.files.pending))}
          {this.tile(t('files_retrying'), num(o.files.retrying))}
          {this.tile(t('files_given_up'), num(o.files.givenUp), null, o.files.givenUp > 0)}
          {this.tile(t('ocr_pages'), num(o.ocrPages))}
          {this.tile(t('seconds_per_page'), o.secondsPerPage === null ? '–' : `${o.secondsPerPage} s`)}
          {this.tile(t('slowest_page'), o.slowestSecondsPerPage === null ? '–' : `${o.slowestSecondsPerPage} s`)}
          {this.tile(t('timeout'), `${o.timeout} s`, null, recommended !== null && recommended > o.timeout)}
        </div>

        {recommended !== null && recommended > o.timeout && (
          <Alert type="warning" dismissible={false}>
            {t('timeout_too_low', { slowest: o.slowestSecondsPerPage, recommended })}
          </Alert>
        )}

        <p className="helpText">{t('last_extracted', { ago: ago(o.lastExtractedAt) })}</p>

        {o.failures.length > 0 && (
          <div className="UploadOcrStats-failures">
            <h4>{t('failures_title')}</h4>
            <table className="UploadOcrStats-table">
              <thead>
                <tr>
                  <th>{t('file')}</th>
                  <th>{t('attempts')}</th>
                  <th>{t('error')}</th>
                  <th>{t('when')}</th>
                </tr>
              </thead>
              <tbody>
                {o.failures.map((f) => (
                  <tr>
                    <td>
                      #{f.fileId} {f.name}
                    </td>
                    <td>{f.givenUp ? t('given_up', { attempts: f.attempts }) : f.attempts}</td>
                    <td>
                      <code className="UploadOcrStats-error">{f.error}</code>
                    </td>
                    <td>{ago(f.at)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            <Button className="Button" icon="fas fa-redo" loading={this.retrying} onclick={() => this.retry()}>
              {t('retry')}
            </Button>
          </div>
        )}
      </section>
    );
  }

  search(s: Stats) {
    const mc = s.search.manticore;

    return (
      <section className="UploadOcrStats-section">
        <h3>{t('search_title')}</h3>

        {mc === null ? (
          <p>{t('search_database')}</p>
        ) : (
          <>
            <p>
              {this.status(mc.reachable, 'Manticore')} {mc.reachable ? t('search_manticore') : t('search_fallback')}
              {mc.error && <code className="UploadOcrStats-error">{mc.error}</code>}
            </p>
            <div className="UploadOcrStats-grid">
              {this.tile(t('indexed_posts'), num(mc.posts))}
              {this.tile(t('indexed_attachments'), num(mc.attachments))}
            </div>
            <p className="helpText">{t('last_rebuild', { ago: ago(s.search.lastRebuildAt) })}</p>
          </>
        )}
      </section>
    );
  }

  status(ok: boolean, label: Mithril.Children) {
    return (
      <span className={`UploadOcrStats-status UploadOcrStats-status--${ok ? 'ok' : 'down'}`}>
        <i className={ok ? 'fas fa-check-circle' : 'fas fa-times-circle'} aria-hidden="true" /> {label}
      </span>
    );
  }

  tile(label: Mithril.Children, value: Mithril.Children, suffix: string | null = null, warn = false) {
    return (
      <div className={`UploadOcrStats-tile${warn ? ' UploadOcrStats-tile--warn' : ''}`}>
        <div className="UploadOcrStats-value">
          {value}
          {suffix && <small> {suffix}</small>}
        </div>
        <div className="UploadOcrStats-label">{label}</div>
      </div>
    );
  }
}
