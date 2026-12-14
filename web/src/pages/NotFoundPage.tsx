import { useEffect } from 'react';
import { Link } from 'react-router-dom';
import { useTranslation } from 'react-i18next';

/**
 * Shown for any URL the app does not know, instead of silently sending the
 * visitor to the home page. The page is a SPA, so nginx still answers 200;
 * the robots meta tag keeps search engines from indexing these URLs.
 */
export default function NotFoundPage({ homePath = '/' }: { homePath?: string }) {
  const { t } = useTranslation();

  useEffect(() => {
    const previousTitle = document.title;
    const robots = document.createElement('meta');
    robots.name = 'robots';
    robots.content = 'noindex';
    document.head.appendChild(robots);
    document.title = t('notFound.title');
    return () => {
      robots.remove();
      document.title = previousTitle;
    };
  }, [t]);

  return (
    <section className="max-w-xl mx-auto px-4 py-24 text-center">
      <p className="text-6xl font-bold text-[var(--color-primary)]">404</p>
      <h1 className="mt-4 text-2xl font-semibold text-gray-900">{t('notFound.title')}</h1>
      <p className="mt-3 text-gray-600">{t('notFound.body')}</p>
      <Link to={homePath} className="btn btn-primary mt-8 inline-flex">
        {t('notFound.back')}
      </Link>
    </section>
  );
}
