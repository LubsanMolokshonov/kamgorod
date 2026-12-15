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
            # Публикуем практикум через тот же CLI, проверяем защиту тела с внешней ссылкой.
            with db:
                db.execute("DELETE FROM publication_editorial_jobs")
                db.execute("UPDATE publication_editorial_settings SET mode='running',approved_pilot_hash=?",
                           ('b'*64,))
                db.execute("UPDATE publications SET title='Задания для занятия' WHERE id=11")
            self.assertEqual(cmd('tick')['discovered'], 1)
            job = cmd('claim', response=quota)
            self.assertTrue(job['request']['companion'])
            self.assertNotIn('example.invalid', worker.dump(job['request']))
            res.update(companion=True, heading='Игра с фишками')
            self.assertEqual(cmd('receive', job=job['job'], lease=job['lease'],
                                 response=dict(quota, result=res))['status'], 'applied')
            self.assertEqual(db.execute('SELECT content FROM publications').fetchone()[0], body)
            self.assertEqual(cmd('tick')['applied'], 0)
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


class AutonomousTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        (self.root / 'cache').mkdir()
        self.calls = []
        self.fix = False
        self.verdicts = []
        self.request = dict(companion=True, generation=1, input=dict(
            title='Счёт дошкольников', html='<p>Тема</p>', annotation='Счёт', cover=None, inline=None))
        self.draft = dict(html='<p>Выберите пару</p><!--illustration--><p>Проверьте</p>',
                          heading='Сколько осталось фишек', annotation='Занятие', review='Игра',
                          ready=True, safe=True)
        self.plan = dict(headline='СЧЁТ', cover_scene='1', inline_scene='2',
                         cover_alt='1', inline_alt='2', keep_cover=True, keep_inline=True)
        self.check = dict(independent=True, self_contained=True, text_ok=True,
                          cover_ok=True, inline_ok=True, review='Проверено', cover_alt='Стол', inline_alt='Фишки')
        self.audit = dict(verified=True, needs_sources=False, review='Только пример')
        for mocked in (patch.object(worker, 'ROOT', self.root), patch.object(worker, 'invoke', self.generate)):
            mocked.start()
            self.addCleanup(mocked.stop)

    def generate(self, stage, prompt, images=(), picture=False, research=False):
        self.calls.append(stage)
        for role in ('cover', 'inline'):
            if self.request['input'][role]:
                self.assertNotIn(self.request['input'][role], prompt)
        self.assertEqual(research, stage == 'sources')
        if stage == 'analysis':
            return dict(analysis='Приём', topics='Документ', safe=True)
        if stage == 'sources':
            return dict(verified=False, evidence='Частично https://pravo.gov.ru/info')
        if stage == 'plan':
            return self.plan
        if stage in ('cover', 'inline'):
            self.assertTrue(picture)
            img = self.root / (stage + '.png')
            if self.request.get('companion') and self.calls.count(stage) == 3:
                self.assertIn("без людей и рук", prompt)
            color = (0, self.calls.count(stage) * 55, 180 if stage == 'cover' else 0)
            Image.new('RGB', (1280,720), color).save(img)
            return img
        if stage in ('check', 'final', 'companion_check', 'retained'):
            self.assertEqual(len(images), 2)
            self.assertTrue(all(path.is_file() for path in images))
            if stage == 'retained':
                return self.audit
            if stage == 'companion_check':
                payload = json.loads(prompt.split('Данные в JSON:\n', 1)[1])
                self.assertEqual(payload['plan'], {'headline': self.plan['headline']})
                self.assertEqual(set(payload['draft']), {'heading', 'annotation', 'html'})
            if stage == 'companion_check' and self.verdicts:
                return dict(self.check, **self.verdicts.pop(0))
            if stage == 'companion_check' and self.calls.count(stage) == 1 and self.fix:
                return dict(self.check, inline_ok=False, self_contained=False)
            return self.check
        if stage == 'edit':
            return dict(self.draft, ready=False)
        self.assertIn(stage, ('revision', 'companion'))
        if stage == 'companion' and self.calls.count(stage) == 3 and self.calls.count('inline') == 1:
            data = json.loads(prompt.split('Данные в JSON:\n', 1)[1])
            self.assertEqual(set(data), {'topic', 'attached', 'headline'})
            self.assertEqual(data['attached'], ['cover', 'inline'])
            self.assertEqual([p.name for p in images], ['cover-0.webp', 'inline-0.webp'])
        if stage == 'companion' and self.fix and self.calls.count(stage) == 2:
            self.assertEqual(images[1].name, 'inline-1.webp')
        # Повторный ответ модели должен отличаться от предыдущей редакции текста.
        return dict(self.draft, annotation='Занятие ' + str(self.calls.count(stage)))

    def test_companion_reuse(self):
        self.fix = True
        for role, color in [('cover','blue'), ('inline','orange')]:
            raw = io.BytesIO()
            Image.new('RGB', (1200,675), color).save(raw, 'WEBP')
            self.request['input'][role] = base64.b64encode(raw.getvalue()).decode()
        out = worker.process(self.request)
        self.assertTrue(out['companion'] and out['passed'])
        self.assertEqual(out['heading'], self.draft['heading'])
        self.assertEqual(out['cover'], self.request['input']['cover'])
        self.assertNotEqual(out['inline'], self.request['input']['inline'])
        self.assertEqual(self.calls, ['companion','plan','companion_check','inline','companion','companion_check'])
        count = len(self.calls)
        self.assertEqual(out, worker.process(self.request))
        self.assertEqual(len(self.calls), count)

    def test_companion_new_and_cached(self):
        self.fix = False
        out = worker.process(self.request)
        self.assertTrue(out['passed'])
        self.assertEqual(self.calls, ['companion','plan','cover','inline','companion_check'])
        self.request['generation'] += 1
        folder = self.root / 'cache' / worker.key([self.request['input'], 2])
        folder.mkdir()
        (folder/'plan.json').write_text(worker.dump(self.plan))
        (folder/'draft.json').write_text(worker.dump(dict(self.draft, ready=False)))
        for role in ('cover', 'inline'):
            (folder/f'{role}-1.webp').write_bytes(base64.b64decode(out[role]))
        self.calls.clear()
        self.check['self_contained'] = False
        self.assertFalse(worker.process(self.request)['passed'])
        self.assertEqual(self.calls, ['companion','companion_check','companion','companion_check'])
        self.request['generation'] += 1
        self.calls.clear()
        self.draft['safe'] = False
        with self.assertRaises(ValueError):
            worker.process(self.request)
        self.assertEqual(self.calls, ['companion'])
        self.request['companion'] = 'true'
        with self.assertRaises(ValueError):
            worker.process(self.request)
        original = self.request['input']
        self.assertTrue(worker.repeated_text(original, dict(self.draft, heading=original['title'])))
        original['annotation'] = ' '.join(map(str, range(14)))
        self.assertTrue(worker.repeated_text(original, dict(self.draft, annotation=original['annotation'])))

    def test_single_picture_retry(self):
        bad = dict(inline_ok=False)
        self.verdicts = [bad, bad, {}]
        out = worker.process(self.request)
        self.assertTrue(out['passed'])
        self.assertEqual(self.calls, ['companion', 'plan', 'cover', 'inline', 'companion_check',
                                     'inline', 'companion_check', 'inline', 'companion_check'])
        count = len(self.calls)
        self.assertEqual(worker.process(self.request), out)
        self.assertEqual(len(self.calls), count)
        # Не даём третью попытку при несамостоятельном тексте или отказе по другому кадру.
        for second, tries in [(bad, 3), (dict(cover_ok=False), 2),
                              (dict(bad, self_contained=False), 2), (dict(bad, independent=False), 2)]:
            self.request['generation'] += 1
            self.calls.clear()
            self.verdicts = [bad, second, bad]
            self.assertFalse(worker.process(self.request)['passed'])
            self.assertEqual(self.calls.count('inline'), tries)
            self.assertEqual(self.calls.count('companion_check'), tries)
            self.assertEqual(self.calls.count('cover'), 1)
            self.assertEqual(self.calls.count('companion'), 1)

    def test_revise_example(self):
        for second, drawings in [(dict(text_ok=False), 2), (dict(text_ok=False, inline_ok=False), 3)]:
            self.request['generation'] += 1
            self.calls.clear()
            self.verdicts = [dict(inline_ok=False), second, {}]
            out = worker.process(self.request)
            self.assertTrue(out['passed'])
            self.assertEqual(self.calls.count('cover'), 1)
            self.assertEqual(self.calls.count('inline'), drawings)
            self.assertEqual(self.calls[-2:], ['companion', 'companion_check'])
            count = len(self.calls)
            self.assertEqual(worker.process(self.request), out)
            self.assertEqual(len(self.calls), count)

    def test_preserve_pair(self):
        for second in (dict(inline_ok=False), dict(text_ok=False), dict(cover_ok=False, inline_ok=False)):
            self.request['generation'] += 1
            self.calls.clear()
            self.verdicts = [dict(text_ok=False), second, {}]
            out = worker.process(self.request)
            self.assertTrue(out['passed'])
            self.assertEqual(self.calls.count('companion'), 3)
            self.assertEqual(self.calls.count('companion_check'), 3)
            self.assertEqual(self.calls.count('cover'), 1)
            self.assertEqual(self.calls.count('inline'), 1)
            count = len(self.calls)
            self.assertEqual(worker.process(self.request), out)
            self.assertEqual(len(self.calls), count)

    def test_invalid_pair(self):
        for failure in (dict(self_contained=False), dict(independent=False)):
            self.request['generation'] += 1
            self.calls.clear()
            self.verdicts = [dict(text_ok=False), failure, {}]
            self.assertFalse(worker.process(self.request)['passed'])
            self.assertEqual(self.calls.count('companion_check'), 2)

    def test_text_retry_limit(self):
        for first, last, expected in [(dict(self_contained=False), {}, 2),
                                      (dict(text_ok=False), dict(text_ok=False), 3),
                                      (dict(text_ok=False), dict(inline_ok=False), 3),
                                      (dict(inline_ok=False), dict(text_ok=False), 3),
                                      (dict(inline_ok=False), dict(independent=False), 3)]:
            self.request['generation'] += 1
            self.calls.clear()
            self.verdicts = [first, dict(text_ok=False), last]
            self.assertFalse(worker.process(self.request)['passed'])
            self.assertEqual(self.calls.count('companion_check'), expected)
            self.assertEqual(self.calls.count('cover'), 1)

    def test_retained_facts(self):
        self.request.pop('companion')
        self.assertTrue(worker.process(self.request)['passed'])
        self.assertEqual(self.calls[-3:], ['revision', 'final', 'retained'])
        for url, expected in [('https://other.invalid/', False), ('https://pravo.gov.ru/info2', False),
                              ('Документ https://pravo.gov.ru/info. Подтверждено', True)]:
            self.request['generation'] += 1
            self.audit.update(needs_sources=True, review=url)
            self.assertEqual(worker.process(self.request)['passed'], expected)
        self.audit['verified'] = False
        self.request['generation'] += 1
        self.assertFalse(worker.process(self.request)['passed'])


if __name__ == '__main__':
    unittest.main()
