# MIT License
#
# Copyright (c) 2026 Gensou Heboreal
#
# Permission is hereby granted, free of charge, to any person obtaining a copy
# of this software and associated documentation files (the "Software"), to deal
# in the Software without restriction, including without limitation the rights
# to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
# copies of the Software, and to permit persons to whom the Software is
# furnished to do so, subject to the following conditions:
#
# The above copyright notice and this permission notice shall be included in all
# copies or substantial portions of the Software.
#
# THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
# IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
# FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
# AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
# LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
# OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
# SOFTWARE.
"""Portable regexp reference extension. Python re syntax is host-specific."""
import math
import re

def spoon_setup(spoon):
    def fail(name, message):
        raise spoon.SpoonError(name, message)

    def integer(value):
        if type(value) not in (int, float) or (isinstance(value, float) and not math.isfinite(value)) or int(value) != value:
            fail('TypeError', 'An integer number is required')
        return int(value)

    def limit(value):
        if value is None:
            return None
        value = integer(value)
        if value < 0:
            fail('ValueError', 'Count must be nonnegative')
        return value

    class Pattern:
        def __init__(self,pattern,flags):
            if not isinstance(pattern,str) or not isinstance(flags,str): fail('TypeError','Expected pattern and flags strings')
            if any(c not in 'im' for c in flags) or len(set(flags))!=len(flags): fail('ValueError','Invalid regexp flags')
            self.re=re.compile(pattern,(re.I if 'i' in flags else 0)|(re.M if 'm' in flags else 0))
            self.pattern,self.flags=pattern,flags
            self.last=None; self.subject=None; self.done=False

        def search(self,text,index=0,resume=False):
            if not isinstance(text,str): fail('TypeError','Expected string')
            if resume and index is None:
                if self.subject==text:
                    if self.done: return None
                    index=self.last if self.last is not None else 0
                else: index=0
            index=integer(index)
            if index<0: fail('ValueError','Negative regexp index')
            m=self.re.search(text,index) if index<=len(text) else None
            self.subject=text; self.done=m is None
            self.last=None if m is None else m.end() if m.end()>m.start() else m.end()+1
            return m

    def info(m):
        return None if m is None else {'match':m[0],'capture':list(m.groups()),'index':m.start(),'groups':m.groupdict()}

    export=spoon.export_function
    @export('regexp_init',['self', 'pattern', ':', 'string', 'flags', ':', 'string', '=', ''])
    def init(api,self,pattern,flags): self.payload=Pattern(pattern,flags)

    methods={'init':init}
    for name in ('match','test','search','exec'):
        args=['self','text',':','string','index','=',None if name=='exec' else 0]
        def make(name,args):
            @export('regexp_'+name,args)
            def fn(api,self,text,index):
                m=self.payload.search(text,index,name=='exec')
                if name=='exec': return info(m)
                if name=='test': return m is not None
                if name=='search': return -1 if m is None else m.start()
                return None if m is None else m[0]
            return fn
        methods[name]=make(name,args)

    @export('regexp_last_index',['self'])
    def last_index(api,self): return self.payload.last
    methods['last_index']=last_index

    @export('regexp_match_all',['self', 'text', ':', 'string', 'count', '=', None])
    def match_all(api,self,text,count):
        count=limit(count); result=[]
        if count==0: return result
        for m in self.payload.re.finditer(text):
            result.append(m[0])
            if count is not None and len(result)>=count: break
        return result
    methods['match_all']=match_all

    @export('regexp_replace',['self', 'replacement', 'text', ':', 'string', 'count', '=', None])
    def replace(api,self,replacement,text,count):
        count=limit(count)
        if not isinstance(replacement,str) and not callable(replacement): fail('TypeError','Expected string or replacement function')
        if count==0: return text
        result=[]; end=0
        for i,m in enumerate(self.payload.re.finditer(text)):
            if count is not None and i>=count: break
            value=api.call(replacement,m[0],api.to_array(list(m.groups())),m.start(),text,api.to_object(m.groupdict())) if callable(replacement) else replacement
            if not isinstance(value,str): fail('TypeError','Replacement must return string')
            result.extend([text[end:m.start()],value]); end=m.end()
        result.append(text[end:]); return ''.join(result)
    methods['replace']=replace

    @export('regexp_split',['self', 'text', ':', 'string', 'maxsplit', '=', None])
    def split(api,self,text,maxsplit):
        maxsplit=limit(maxsplit)
        if maxsplit==0: return [text]
        result=[]; end=0
        for i,m in enumerate(self.payload.re.finditer(text)):
            if maxsplit is not None and i>=maxsplit: break
            result.append(text[end:m.start()]); end=m.end()
        result.append(text[end:]); return result
    methods['split']=split
    @spoon.export_type('regexp', 'native')
    def regexp(api, members):
        members.update(methods)
        return members
