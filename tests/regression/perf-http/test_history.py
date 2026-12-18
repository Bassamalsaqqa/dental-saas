import unittest
import history
import collect


class HistoryTest(unittest.TestCase):
    def test_order(self):
        keys = {k:list(range(1,n+1)) for k,n in zip(history.tables,history.profiles[325])}
        events = history.oracle(325,keys)
        self.assertEqual([4,3,2,1,3,2,4,1], [e[3] for e in events[:8]])
        self.assertEqual([100,100,100,25],[len(events[i:i+100]) for i in range(0,325,100)])
        self.assertEqual('RecordR1X62',events[204][-1])
        keys['appointments'][0] = 2
        with self.assertRaises(AssertionError):
            history.oracle(325,keys)

    def test_scope(self):
        counts = history.counts(24)
        snapshot = dict(visits=24,counts=counts,hashes={k:['a'*64,'b'*64] for k in counts},
                        identity=dict(schema='a'*64,indexes='b'*64,migrations='c'*64,php='8.4',database='10.11'))
        collect.validate_snapshot(snapshot,24,history.version)
        counts['examinations'][1] = 0
        with self.assertRaises(AssertionError):
            collect.validate_snapshot(snapshot,24,history.version)
