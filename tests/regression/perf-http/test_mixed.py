import unittest
import mixed
import collect
from test_collect import fixture


class MixedTest(unittest.TestCase):
    def setUp(self):
        keys = dict(staff=47,suppliers={f'Partner{i:05d} Supplier':957-3*i for i in range(100)})
        self.rows = mixed.directory(100,keys,collect.origin)

    def test_contract(self):
        for start,length in [(0,100),(100,100),(0,201),(-1,100)]:
            rows = self.rows[start:][:length]
            page = dict(data=rows,draw=1,recordsTotal=200,recordsFiltered=200)
            mixed.verify(page,self.rows,start,length,'','')
            for key,value in dict(id=999,name='foreign',outstanding=None,status='',activity_count=True,link='').items():
                with self.assertRaises(AssertionError):
                    mixed.verify(dict(page,data=[dict(rows[0],**{key:value})]+rows[1:]),self.rows,start,length,'','')
        for i,kind in enumerate(('clinical_provider','supplier')):
            page = dict(data=[self.rows[i]],draw=1,recordsTotal=100,recordsFiltered=1)
            mixed.verify(page,self.rows,0,100,kind,'partner00000')
            with self.assertRaises(AssertionError):
                mixed.verify(page,self.rows,0,100,kind,'ForeignSentinel')

    def test_public_snapshot(self):
        snapshot = fixture(100)
        snapshot['counts'].update(finances=[200,2],provider_payouts=[100,1],settings=[1,1],clinic_users=[2,0],
                                  users=[1,0],activity_logs=[0,0],inventory=[0,0],inventory_supplier_links=[0,0])
        snapshot['hashes'] = {k:['a'*64,'b'*64] for k in snapshot['counts']}
        with self.assertRaises(AssertionError):
            collect.validate_snapshot(snapshot,100,True)
        del snapshot['focus'],snapshot['other']
        collect.validate_snapshot(snapshot,100,True)
        snapshot['counts']['finance_payments'][1] = 1
        with self.assertRaises(AssertionError):
            collect.validate_snapshot(snapshot,100,True)

    def test_history(self):
        node = 'class="patient-timeline-node"'
        payout = node+'/finance/7 Partner00000 Clinical PERF0I0'
        invoice = node+'/finance/7'
        visits = node+'VisitPerf0'
        mixed.check_history(payout+invoice+visits)
        for bad in (invoice+payout+visits,payout+visits,payout+invoice+invoice+visits):
            with self.assertRaises(AssertionError):
                mixed.check_history(bad)
