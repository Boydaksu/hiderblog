from pathlib import Path
import json, sys
root = Path(__file__).resolve().parent
tr = json.loads((root / 'ST95_TRACKER.json').read_text(encoding='utf-8'))
tasks = {t['id']: t for t in tr['tasks']}
assert len(tasks) == len(tr['tasks']), 'duplicate task id'
seen, visiting = set(), set()
def visit(k):
    assert k in tasks, 'missing dependency: ' + k
    assert k not in visiting, 'dependency cycle: ' + k
    if k in seen: return
    visiting.add(k)
    for d in tasks[k]['depends_on']: visit(d)
    visiting.remove(k); seen.add(k)
for k in tasks: visit(k)
reqs = tr['requirements']
owned = [r for t in tasks.values() for r in t['requirements']]
assert len(owned) == len(set(owned)) and set(owned) == set(reqs), 'requirement coverage mismatch'
for r, item in reqs.items():
    assert r in tasks[item['owner_task']]['requirements'], 'owner mismatch: ' + r
    if item['status'] == 'accepted':
        assert item['evidence'], 'accepted requirement lacks evidence: ' + r
for t in tasks.values():
    if t['status'] == 'accepted':
        assert (t['implementation_status'], t['review_status'], t['test_status'], t['acceptance_status']) == ('implemented','passed','passed','accepted'), t['id']
        assert t['evidence'] and (root / t['report']).is_file(), 'accepted task lacks evidence/report: ' + t['id']
        assert all(tasks[d]['status']=='accepted' for d in t['depends_on']), 'unaccepted dependency: ' + t['id']
        assert all(reqs[r]['status']=='accepted' for r in t['requirements']), 'unaccepted requirement: ' + t['id']
print(f"Tracker structural validation OK: {len(tasks)} tasks, {len(reqs)} requirements. This is NOT product test evidence.")
