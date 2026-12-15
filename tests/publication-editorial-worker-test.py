"""Запуск без сети, подписки, Docker, SSH и рабочих данных."""
import base64
import io
import json
import shutil
import sqlite3
import time
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'scripts/journal-worker'))
import driver
import subscription
import worker


class EditorialTest(unittest.TestCase):
    def test_limit(self):
        def limit(percent, reset=20):
            return {'usedPercent': percent, 'resetsAt': reset}
        for window in (limit(70), limit(100), limit(80, 8), limit(2, 8), {}, limit(-1)):
            with self.assertRaises(subscription.Hold):
                subscription.parse_limits({'rateLimits': {'primary': window}}, 10)
        state = {'rateLimits': {'primary': limit(30), 'secondary': limit(69, 25)}}
        self.assertEqual(subscription.parse_limits(state, 10), {'percent': 69, 'reset': 25})
        state['rateLimits']['secondary'] = limit(70, 25)
        with self.assertRaises(subscription.Hold) as e:
            subscription.parse_limits(state, 10)
        self.assertEqual(e.exception.quota, {'percent': 70, 'reset': 25})
        with self.assertRaises(subscription.Hold):
            subscription.parse_limits({'rateLimits': {'primary': limit(12), 'rateLimitReachedType': 'plan'}}, 10)

    def test_subscription_only(self):
        self.assertFalse(any('KEY' in k or 'TOKEN' in k for k in subscription.ENV))
        self.assertIn('forced_login_method="chatgpt"', subscription.AUTH)
        with patch.object(subscription, 'quota', side_effect=subscription.Hold()), \
             patch.object(subprocess, 'run') as command:
            with self.assertRaises(subscription.Hold):
                subscription.invoke('test', 'test')
            command.assert_not_called()
        with patch.object(subprocess, 'run', return_value=subprocess.CompletedProcess([], 0, b'API key')), \
             patch.object(subprocess, 'Popen') as server:
            with self.assertRaises(subscription.Hold):
                subscription.quota()
            server.assert_not_called()

    def test_controller(self):
        with patch.object(driver, 'site', return_value={'status':'pilot'}) as site, \
             patch.object(driver, 'remote') as remote:
            self.assertEqual(driver.cycle()['status'], 'pilot')
            remote.assert_not_called()
            site.return_value = {'status':'paused'}
            self.assertEqual(driver.cycle()['status'], 'paused')
            remote.assert_not_called()
        with patch.object(driver, 'site', side_effect=[{'status':'pilot','applied':0,'resume':12},
                 {'status':'hold'}]) as site, patch.object(driver, 'remote', return_value={'status':'hold'}):
            self.assertEqual(driver.cycle()['status'], 'hold')
            site.assert_called_with('claim', pilot=12, response={'status':'hold'})
        job = {'status':'claimed', 'job':1, 'lease':'never-leaves-site', 'request':{'action':'process'}}
        with patch.object(driver, 'site', side_effect=[{'status':'running','applied':0}, job, {'status':'review'}]) as site, \
             patch.object(driver, 'remote', side_effect=[{'status':'ok'}, {'status':'review'}]) as remote:
            self.assertEqual(driver.cycle()['status'], 'review')
            remote.assert_called_with(job['request'])
            site.assert_called_with('receive', job=1, lease='never-leaves-site', response={'status':'review'})

    def test_php_channel(self):
        repo = Path(__file__).resolve().parents[1]
        with tempfile.TemporaryDirectory(prefix='journal-ui-') as tmp:
            root = Path(tmp)
            subprocess.run(['php', repo/'tests/ui/publication-editorial-fixture.php','setup'],
                           cwd=root, stdout=subprocess.DEVNULL, check=True)
            script = root/'web/scripts/publication-editorial.php'
            script.parent.mkdir()
            shutil.copyfile(repo/'scripts/publication-editorial.php', script)
            db = sqlite3.connect(root / 'test.sqlite')
            with db:
                row = db.execute('SELECT package FROM publication_editorial_revisions').fetchone()
                package = json.loads(row[0])
                db.execute("DELETE FROM publication_editorial_revisions")
                db.execute("DELETE FROM publication_editorial_jobs")
            def cmd(action, **kw):
                result = subprocess.run(['php',script,'--apply',action],input=worker.dump(kw),
                                        text=True,capture_output=True,check=True)
                return json.loads(result.stdout)
            self.assertEqual(cmd('tick')['discovered'], 1)
            self.assertIsNone(cmd('tick')['resume'])
            quota = dict(status='ok',percent=14,reset=int(time.time())+600)
            self.assertEqual(cmd('claim',pilot=11,response={})['status'],'hold')
            self.assertEqual(cmd('claim',pilot=11,response=dict(quota,percent=70))['status'],'idle')
            job = cmd('claim',pilot=11,response=quota)
            self.assertEqual(job['status'],'claimed')
            self.assertEqual(set(job['request']['input']),{'html','annotation','title','cover','inline'})
            self.assertEqual(cmd('tick')['resume'],11)
            self.assertEqual(cmd('claim',pilot=11,response=quota)['status'],'idle')
            res = dict(html='<p>Текст</p><!--illustration--><p>Продолжение</p>',
                       cover=package['cover_data'],inline=package['inline_data'],
                       annotation='Методика',review='Проверено',passed=True,cover_alt='Кадр',inline_alt='Игра')
            self.assertEqual(cmd('receive', job=job['job'], lease=job['lease'],
                                 response=dict(quota, result=res))['status'],'review')
            self.assertIsNone(cmd('tick')['resume'])
            self.assertEqual(db.execute('SELECT content FROM publications').fetchone()[0],'<p>Исходник</p>')
            for body, reason in [
                ('<p>Почта example@example.invalid</p>', 'личные данные'),
                ('<p><a href="https://example.invalid/">Текст</a></p>', 'ссылки'),
            ]:
                with db:
                    db.execute("DELETE FROM publication_editorial_revisions")
                    db.execute("DELETE FROM publication_editorial_jobs")
                    db.execute("UPDATE publications SET content=? WHERE id=11", (body,))
                self.assertEqual(cmd('tick')['discovered'], 1)
                self.assertEqual(cmd('claim',pilot=11,response=quota), {'status':'review'})
                error = db.execute('SELECT error FROM publication_editorial_jobs').fetchone()[0]
                self.assertIn(reason,error)
                self.assertNotIn('example',error)
            db.close()

    def test_cache_and_check(self):
        original = {'input': {'title':'Заголовок', 'html':'<p>Игра</p>', 'annotation':'Аннотация',
                              'cover':None, 'inline':None}, 'generation':1}
        calls = []
        def invoke(stage, prompt, *args, **kwargs):
            calls.append(stage)
            if stage == 'analysis':
                self.assertNotIn('Заголовок', prompt)
                return dict(analysis='сохранить',topics='Санитарные правила',safe=True)
            if stage == 'sources':
                self.assertTrue(kwargs['research'])
                self.assertNotIn('<p>Игра</p>', prompt)
                return dict(evidence='https://pravo.gov.ru/',verified=True)
            self.assertFalse(kwargs.get('research'))
            if stage in ('edit', 'revision'):
                return dict(html='<p>Игра</p><!--illustration--><p>Далее</p>', annotation='Пример',
                            ready=True, review='OK')
            if stage == 'plan':
                return dict(headline='ИГРА', cover_scene='1', inline_scene='2',
                            cover_alt='1', inline_alt='2',keep_cover=True,keep_inline=False)
            if stage in ('cover','inline'):
                if stage == 'inline' and calls.count(stage) == 1:
                    raise subscription.Hold()
                f = root / (stage + '.png')
                Image.new('RGB',(1280,720), 'blue' if stage == 'cover' else 'green').save(f)
                return f
            return dict(text_ok=True, cover_ok=True, inline_ok=calls.count('check') > 1, review='Кадр',
                        cover_alt='Обложка', inline_alt='Игра')
        with tempfile.TemporaryDirectory() as tmp, patch.object(worker,'ROOT',Path(tmp)), \
             patch.object(worker,'invoke',side_effect=invoke):
            root=Path(tmp)
            (root/'cache').mkdir()
            with self.assertRaises(subscription.Hold):
                worker.process(original)
            out = worker.process(original)
            self.assertTrue(out['passed'])
            self.assertEqual(calls.count('edit'),1)
            self.assertEqual(calls.count('cover'),1)
            self.assertEqual(calls.count('inline'),3)
            self.assertEqual(calls.count('check'),2)
            self.assertEqual(Image.open(io.BytesIO(base64.b64decode(out['cover']))).size,(1200,675))
            count = len(calls)
            self.assertEqual(worker.process(original),out)
            self.assertEqual(len(calls),count)
            # Редакторское уточнение требует повторной проверки текста и ручного решения.
            folder = root/'cache'/worker.key([original['input'], 1])
            (folder/'editor-notes.txt').write_text('Уточнить пример')
            revised = worker.process(original)
            self.assertFalse(revised['passed'])
            self.assertEqual(calls[count:], ['revision','final'])
            self.assertEqual(revised['cover'], out['cover'])
            self.assertEqual(revised['inline'], out['inline'])
            self.assertEqual(worker.process(original), revised)
            self.assertEqual(calls[count:], ['revision','final'])
            original['input'].update(title='Другой заголовок',cover=out['cover'])
            worker.process(original)
            self.assertEqual(calls.count('analysis'),1)
            self.assertEqual(calls.count('edit'),2)
            self.assertEqual(calls.count('cover'),1)


if __name__ == '__main__':
    unittest.main()
