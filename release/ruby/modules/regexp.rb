# frozen_string_literal: true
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

# Ruby regexp reference extension. Patterns and i/m flags use Ruby Regexp semantics.
module SpoonRegexp
  class Pattern
    attr_reader :pattern, :flags, :last
    def initialize(pattern, flags)
      Spoon.fail('TypeError', 'Expected pattern and flags strings') unless pattern.is_a?(String) && flags.is_a?(String)
      Spoon.fail('ValueError', 'Invalid regexp flags') unless flags.each_char.all? { |char| 'im'.include?(char) } && flags.chars.uniq.length == flags.length
      @pattern, @flags = pattern, flags
      @regexp = Regexp.new(pattern, (flags.include?('i') ? Regexp::IGNORECASE : 0) | (flags.include?('m') ? Regexp::MULTILINE : 0))
      @last, @subject, @done = nil, nil, false
    end
    def search(text, index = 0, resume = false)
      Spoon.fail('TypeError', 'Expected string') unless text.is_a?(String)
      if resume && index.nil?
        return nil if @subject == text && @done
        index = @subject == text ? @last || 0 : 0
      end
      index = Spoon.integer(index)
      Spoon.fail('ValueError', 'Negative regexp index') if index < 0
      match = index > text.length ? nil : @regexp.match(text, index)
      @subject, @done = text, match.nil?
      @last = match ? match.end(0) + (match.end(0) == match.begin(0) ? 1 : 0) : nil
      match
    end
    def matches(text)
      Enumerator.new { |output| text.scan(@regexp) { output << Regexp.last_match } }
    end
  end

  def self.limit(value)
    return nil if value.nil?
    value = Spoon.integer(value)
    Spoon.fail('ValueError', 'Count must be nonnegative') if value < 0
    value
  end

  def self.spoon_setup(api)
    methods = Spoon::ObjectValue.new
    register = lambda do |name, arguments, &implementation|
      methods[name] = api.export_function('regexp_' + name, arguments, &implementation)
    end
    register.call('init', ['self', 'pattern', ':', 'string', 'flags', ':', 'string', '=', '']) do |_, receiver, pattern, flags|
      receiver.payload = Pattern.new(pattern, flags)
      nil
    end
    %w[match test search exec].each do |name|
      register.call(name, ['self', 'text', ':', 'string', 'index', '=', name == 'exec' ? nil : 0]) do |_, receiver, text, index|
        match = receiver.payload.search(text, index, name == 'exec')
        case name
        when 'match' then match && match[0]
        when 'test' then !match.nil?
        when 'search' then match ? match.begin(0) : -1
        when 'exec' then match && {'match' => match[0], 'capture' => match.captures, 'index' => match.begin(0), 'groups' => match.named_captures}
        end
      end
    end
    register.call('last_index', ['self']) { |_, receiver| receiver.payload.last }
    register.call('match_all', ['self', 'text', ':', 'string', 'count', '=', nil]) do |_, receiver, text, count|
      count = limit(count)
      matches = receiver.payload.matches(text)
      count ? matches.take(count).map { |match| match[0] } : matches.map { |match| match[0] }
    end
    register.call('replace', ['self', 'replacement', 'text', ':', 'string', 'count', '=', nil]) do |interface, receiver, replacement, text, count|
      count = limit(count)
      Spoon.fail('TypeError', 'Expected string or replacement function') unless replacement.is_a?(String) || replacement.respond_to?(:call)
      next text if count == 0
      result, ending, handled = ''.dup, 0, 0
      receiver.payload.matches(text).each do |match|
        break if count && handled >= count
        value = replacement.respond_to?(:call) ? interface.call(replacement, match[0], interface.to_array(match.captures), match.begin(0), text, interface.to_object(match.named_captures)) : replacement
        Spoon.fail('TypeError', 'Replacement must return string') unless value.is_a?(String)
        result << text[ending...match.begin(0)] << value
        ending, handled = match.end(0), handled + 1
      end
      result + text[ending..]
    end
    register.call('split', ['self', 'text', ':', 'string', 'maxsplit', '=', nil]) do |_, receiver, text, count|
      count = limit(count)
      next [text] if count == 0
      result, ending, handled = [], 0, 0
      receiver.payload.matches(text).each do |match|
        break if count && handled >= count
        result << text[ending...match.begin(0)]
        ending, handled = match.end(0), handled + 1
      end
      result << text[ending..]
    end
    api.export_type('regexp', 'native') do |_, members|
      members.update(methods)
      members
    end
  end
end

Spoon.register_module(__FILE__, SpoonRegexp)
