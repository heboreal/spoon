#!/usr/bin/env ruby
# frozen_string_literal: true
# Spoon 0.0.0 — standalone Ruby interpreter.
# The implementation is MIT licensed; embedded character tables retain their notices.
#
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


require 'json'
require 'strscan'
require 'base64'
require 'uri'
require 'net/http'
require 'stringio'
require 'monitor'
require 'set'

module Spoon
  VERSION = '0.0.0'

  class JSON5DecodeError < StandardError; end

  class SpoonError < StandardError
    attr_reader :name, :payload, :locations

    def initialize(name, *payload)
      @name, @payload, @locations = name, payload, []
      super("#{name}: #{payload.map(&:to_s).join(', ')}")
    end

    def value = [name, *payload]
  end

  def self.fail(name, message) = raise(SpoonError.new(name, message))

  def self.scalar_text(value)
    text = value.encode(Encoding::UTF_8)
    fail('ValueError', 'Invalid Unicode string') unless text.valid_encoding?
    text.freeze
  rescue EncodingError => error
    fail('ValueError', error.message)
  end

  def self.text_codec(name)
    fail('TypeError', 'Encoding must be string') unless name.is_a?(String)
    %w[utf8 utf-8].include?(name.downcase) ? Encoding::UTF_8 : Encoding.find(name)
  rescue ArgumentError => error
    fail('ValueError', error.message)
  end

  class Document
    attr_accessor :value
    attr_reader :source, :label, :spans

    def initialize(source, label)
      @source, @label = source, label || '<source>'
      @spans = {}.compare_by_identity
    end

    def report(first, last)
      before = source.byteslice(0, first)
      line = before.count("\n") + 1
      column = (before.rpartition("\n").last || before).gsub("\t", '    ').length
      excerpt = source.byteslice(first - before.rpartition("\n").last.bytesize..).split("\n", 2).first.to_s.gsub("\t", '    ')
      left = [0, column - 29].max
      "#{label} line #{line}, column #{column + 1}\n  #{excerpt[left, 77]}\n  #{' ' * (column - left)}#{'~' * [[last - first, 1].max, 77].min}"
    end

    def error(message, offset)
      raise JSON5DecodeError, "#{message}\n#{report(offset, offset + 1)}"
    end

    def mark(value, first, last)
      spans[value] = [first, last] if value.is_a?(Array) || value.is_a?(Hash)
      value
    end
  end

  Token = Struct.new(:value, :first, :last, :kind)

  class Reader
    NUMBER = /[+-]?(?:0[xX][\da-fA-F]+|(?:\d+\.\d*|\.\d+|\d+)(?:[eE][+-]?\d+)?)/
    SPECIAL = /[+-](?:Infinity|NaN)(?![\p{ID_Continue}$])/u
    SYMBOLS = '!%&*+.-/:<=>?@^|~'
    OPENING = {'(' => ')', '[' => ']', '{' => '}'}.freeze
    ESCAPES = {'b' => "\b", 'f' => "\f", 'n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", '0' => "\0"}.freeze

    def initialize(source, label)
      raise TypeError, 'Source must be a string' unless source.is_a?(String)
      begin
        source = source.encode(Encoding::UTF_8)
        raise EncodingError, 'Invalid Unicode source' unless source.valid_encoding?
      rescue EncodingError => error
        raise JSON5DecodeError, error.message
      end
      @document = Document.new(source, label)
      @scan = StringScanner.new(source)
      @tokens, @index = [], 0
    end

    def peek_character = @scan.check(/./m)
    def identifier_start?(character) = character && character.match?(/\A[$_\p{ID_Start}]\z/u)
    def identifier_part?(character) = character && character.match?(/\A[$\u200c\u200d\p{ID_Continue}]\z/u)

    def string
      quote = @scan.getch
      result = +''
      until @scan.eos?
        character = @scan.getch
        if character == quote
          if quote == '`' && peek_character == '`'
            @scan.getch
            result << '`'
            next
          end
          return result
        end
        if quote == '`'
          result << character
          next
        end
        @document.error('Unterminated string', @scan.pos - 1) if ["\n", "\r"].include?(character)
        unless character == '\\'
          result << character
          next
        end
        character = @scan.getch
        break unless character
        if %w[x u].include?(character)
          size = character == 'x' ? 2 : 4
          digits = @scan.scan(/[\da-fA-F]{#{size}}/)
          @document.error('Invalid escape', @scan.pos) unless digits
          point = digits.to_i(16)
          if (0xd800..0xdbff).cover?(point)
            unless @scan.scan(/\\u[dD][c-fC-F][\da-fA-F]{2}/)
              @document.error('Unpaired Unicode surrogate', @scan.pos)
            end
            low = @scan.matched[2..].to_i(16)
            point = 0x10000 + ((point - 0xd800) << 10) + low - 0xdc00
          elsif (0xdc00..0xdfff).cover?(point)
            @document.error('Unpaired Unicode surrogate', @scan.pos)
          end
          result << point.chr(Encoding::UTF_8)
        elsif character == "\r"
          @scan.getch if peek_character == "\n"
        elsif character != "\n"
          result << ESCAPES.fetch(character, character)
        end
      end
      @document.error('Unterminated string', @scan.pos)
    end

    def lex
      literals = {'null' => nil, 'true' => true, 'false' => false, 'Infinity' => Float::INFINITY, 'NaN' => Float::NAN}
      until @scan.eos?
        next if @scan.scan(/[[:space:]\uFEFF]+/u)
        next if @scan.scan(%r{//[^\n]*})
        if @scan.scan(%r{/\*})
          @document.error('Unterminated comment', @scan.pos - 2) unless @scan.scan_until(%r{\*/})
          next
        end
        first = @scan.pos
        character = peek_character
        kind = :value
        if ['"', "'", '`'].include?(character)
          value, kind = string, :string
        elsif '()[]{},;'.include?(character)
          value, kind = @scan.getch, :punct
        else
          previous = @tokens.last
          adjacent = previous && previous.last == first && ([:value, :identifier, :string].include?(previous.kind) || previous.kind == :punct && ')]}'.include?(previous.value))
          sign_operator = ['+', '-'].include?(character) && adjacent
          boundary = first.zero? || @document.source.byteslice(0, first).match?(/[[:space:]\(\[\{,;]\z/u)
          special = !sign_operator && @scan.scan(SPECIAL)
          number = !special && (character.match?(/\d/) || ['+', '-'].include?(character) && !sign_operator || character == '.' && (boundary || previous && previous.kind == :symbol && ['+', '-'].include?(previous.value))) && @scan.scan(NUMBER)
          if special
            value = special.include?('NaN') ? Float::NAN : special.start_with?('-') ? -Float::INFINITY : Float::INFINITY
          elsif number
            if number.end_with?('.') && !@scan.eos? && !peek_character.match?(/[[:space:],;)\]}]/u)
              number = number[0...-1]
              @scan.pos -= 1
            end
            @document.error('Number adjacent to identifier', @scan.pos) if identifier_start?(peek_character)
            value = if number.match?(/\A[+-]?0x/i)
                      Integer(number, 16)
                    elsif number.match?(/[.eE]/)
                      Float(number.sub(/\.(?=[eE]|\z)/, '.0'))
                    else
                      number.to_i(10)
                    end
          elsif identifier_start?(character)
            word = +@scan.getch
            word << @scan.getch while identifier_part?(peek_character)
            value, kind = literals.fetch(word, word), :identifier
          elsif SYMBOLS.include?(character)
            word = +@scan.getch
            until sign_operator || @scan.eos? || !SYMBOLS.include?(peek_character)
              break if ['+', '-'].include?(peek_character) && (@scan.check(NUMBER) || @scan.check(SPECIAL))
              word << @scan.getch
            end
            value, kind = word, :symbol
          else
            value = +''
            until @scan.eos?
              next_character = peek_character
              break if next_character.match?(/[[:space:]\p{Cc}]/u) || (SYMBOLS + "\"'`()[]{},;").include?(next_character)
              value << @scan.getch
            end
            @document.error('Unexpected character', first) if value.empty?
            kind = :string
          end
        end
        @tokens << Token.new(value, first, @scan.pos, kind)
      end
      @tokens << Token.new(nil, @scan.pos, @scan.pos, :eof)
    end

    def value(code = false)
      token = @tokens[@index]
      return container if token.kind == :punct && OPENING.key?(token.value)
      @document.error('Expected value', token.first) if [:eof, :punct].include?(token.kind)
      if !code && [:identifier, :symbol].include?(token.kind) && token.value.is_a?(String)
        @document.error('Expected JSON value', token.first)
      end
      @index += 1
      token.value
    end

    def segment(values, first, last, comma, wrap)
      return values[0] if values.length == 1 && !comma && !wrap
      @document.mark(values, first, last)
    end

    def object_pair
      token = @tokens[@index]
      key = token.kind == :identifier ? @document.source.byteslice(token.first...token.last) : token.value
      unless [:identifier, :string].include?(token.kind) && key.is_a?(String)
        @document.error('Expected object key', token.first)
      end
      @index += 1
      colon = @tokens[@index]
      @document.error('Expected object colon', colon.first) unless colon.kind == :symbol && colon.value == ':'
      @index += 1
      [key, value]
    end

    def container
      opening = @tokens[@index]
      closing = OPENING.fetch(opening.value)
      @index += 1
      body_start = @index
      depth, separated = 0, false
      @tokens[body_start..].each do |token|
        next unless token.kind == :punct
        if OPENING.key?(token.value)
          depth += 1
        elsif ')]}'.include?(token.value)
          break if depth.zero?
          depth -= 1
        elsif token.value == ';' && depth.zero?
          separated = true
          break
        end
      end
      if opening.value == '{' && !separated
        begin
          key, item = object_pair
        rescue JSON5DecodeError
          @index = body_start
        else
          result = {key => item}
          loop do
            token = @tokens[@index]
            if token.kind == :punct && token.value == closing
              @index += 1
              return @document.mark(result, opening.first, token.last)
            end
            @document.error('Expected object comma', token.first) unless token.kind == :punct && token.value == ','
            @index += 1
            token = @tokens[@index]
            if token.kind == :punct && token.value == closing
              @index += 1
              return @document.mark(result, opening.first, token.last)
            end
            key, item = object_pair
            result[key] = item
          end
        end
      end
      values, segments = [], []
      comma, has_separator = false, false
      first_token = @tokens[@index]
      segment_start = first_token.first
      loop do
        token = @tokens[@index]
        @document.error('Unclosed container', opening.first) if token.kind == :eof
        if token.kind == :punct && ')]}'.include?(token.value)
          @document.error('Mismatched delimiter', token.first) unless token.value == closing
          @index += 1
          if has_separator
            segments << segment(values, segment_start, token.first, comma, [:identifier, :symbol].include?(first_token.kind) && values[0].is_a?(String)) unless values.empty?
            result = segments
          else
            result = values.empty? && opening.value == '{' ? {} : values
          end
          return @document.mark(result, opening.first, token.last)
        elsif token.kind == :punct && token.value == ';'
          segments << segment(values, segment_start, token.first, comma, has_separator && [:identifier, :symbol].include?(first_token.kind) && values[0].is_a?(String)) unless values.empty?
          has_separator = true
          values, comma = [], false
          @index += 1
          first_token = @tokens[@index]
          segment_start = first_token.first
        elsif token.kind == :punct && token.value == ','
          @document.error('Unexpected comma', token.first) if values.empty? || comma
          comma = true
          @index += 1
        else
          values << value(true)
          comma = false
        end
      end
    end

    def read
      lex
      values, segments = [], []
      first = @tokens[@index]
      comma, has_separator = false, false
      loop do
        token = @tokens[@index]
        if token.kind == :eof || token.kind == :punct && token.value == ';'
          unless values.empty?
            segments << segment(values, first.first, token.first, comma, has_separator && [:identifier, :symbol].include?(first.kind) && values[0].is_a?(String))
          end
          @document.error('Empty source', token.first) if token.kind == :eof && segments.empty? && !has_separator
          break if token.kind == :eof
          @index += 1
          has_separator = true
          values, comma = [], false
          first = @tokens[@index]
        elsif token.kind == :punct && token.value == ','
          @document.error('Unexpected comma', token.first) if values.empty? || comma
          comma = true
          @index += 1
        else
          values << value(true)
          comma = false
        end
      end
      @document.value = segments.length == 1 ? segments[0] : @document.mark(segments, 0, @document.source.bytesize)
      @document
    end
  end

  def self.loads(source, label = '<source>') = Reader.new(source, label).read.value

  class ParseError < StandardError
    attr_reader :index
    def initialize(message, index = 0)
      @index = index
      super("#{message} (index #{index})")
    end
  end

  AST = Struct.new(:kind, :fields) do
    def [](name) = fields[name]
  end

  Parameter = Struct.new(:name, :types, :has_default, :default, :option)

  def self.ast(kind, **fields) = AST.new(kind, fields)
  def self.token_in?(token, options) = token.is_a?(String) && options.include?(token)

  class Parser
    GROUPS = [
      ['='], ['@', '@*', '@@', '@@*'], ['=>', '=>>'], ['??'], ['?'], [],
      ['||'], ['&&'], ['!'],
      ['<', '<=', '>=', '>', '!=', '==', '<=>', 'is', 'is_not', 'in', 'not_in', '?.', '?..', '?...', 'is_a'],
      ['|', '^'], ['&'], ['<<', '>>'], ['+', '-'],
      ['*', '/', ':/', ':%', '%'], ['each', 'map', 'filter'], ['**'], ['~'], []
    ].freeze
    PRECEDENCE = GROUPS.each_with_index.each_with_object({}) { |(group, index), table| group.each { |operator| table[operator] = index + 1 } }.freeze
    OPERATORS = (PRECEDENCE.keys + ['def', ':', '::']).to_set.freeze
    PREFIX = ['!', '~'].to_set.freeze
    COMPARISONS = ['<', '<=', '>', '>=', '==', '!='].to_set.freeze
    SCOPES = ['.', '..', '...'].to_set.freeze
    DEFAULT_TYPES = %w[null boolean number string array object binary function type namespace iterator stream native].freeze

    attr_accessor :index
    attr_reader :tokens, :type_names

    def initialize(tokens, type_names = nil)
      raise ParseError, 'Expected a token array' unless tokens.is_a?(Array)
      @tokens, @index = tokens, 0
      @type_names = ((type_names || DEFAULT_TYPES).to_a + %w[any const frozen auto]).to_set
    end

    def error(message) = raise(ParseError.new(message, index))
    def peek = tokens[index]
    def at_end? = index >= tokens.length
    def token_in?(token, options) = Spoon.token_in?(token, options)
    def node(kind, **fields) = Spoon.ast(kind, **fields)
    def kind?(value, *kinds) = value.is_a?(AST) && kinds.include?(value.kind)

    def take
      error('Missing value') if at_end?
      value = tokens[index]
      @index += 1
      value
    end

    def syntax_operator?(token)
      token_in?(token, ['~', '^']) && tokens[index + 1].is_a?(String)
    end

    def type_items(items)
      error('Empty type list') if items.empty?
      error('Expected type name or command') unless items.all? { |item| item.is_a?(String) || item.is_a?(Array) }
      items.map { |item| [item] }
    end

    def types(body: false)
      result = []
      while peek == ':'
        take
        group = type_items([take])
        children = nil
        while peek.is_a?(Array) && (!body || tokens[index + 1].is_a?(Array))
          nested = type_items(take)
          (children || group).each { |spec| spec.concat(nested) }
          children = nested
        end
        result.concat(group)
      end
      result
    end

    def path(root)
      steps = []
      until at_end?
        token = peek
        named_scope = kind?(root, :name) && %w[local outer global].include?(root[:value]) && steps.empty?
        break if !named_scope && (token_in?(token, OPERATORS) || syntax_operator?(token))
        break if !named_scope && (token.is_a?(Array) || token.is_a?(Hash))
        mode = ''
        if token_in?(token, SCOPES)
          mode = take
          error('Missing member after scope') if at_end? || token_in?(peek, SCOPES)
        end
        steps << [mode, take]
      end
      node(:path, root: root, steps: steps, types: types)
    end

    def finish
      error('Unexpected token') unless at_end?
    end

    def command
      head = peek
      if [':', '::'].include?(head)
        take
        tree = if head == ':' && token_in?(peek, OPERATORS)
                 expression
               else
                 expression(left: path(node(:value, source: take, quoted: head == '::')))
               end
      elsif token_in?(head, SCOPES)
        tree = expression(left: path(node(:previous)))
      elsif !token_in?(head, OPERATORS) && !syntax_operator?(head)
        tree = expression(left: path(node(:name, value: take)))
      else
        tree = expression(seed: node(:previous))
      end
      finish
      tree
    end

    def raw_tail(precedence, stop_colon)
      result = []
      until at_end?
        token = peek
        break if token == ':' && stop_colon
        break if token_in?(token, PRECEDENCE) && PRECEDENCE[token] < precedence
        result << take
      end
      result
    end

    def call_arguments
      arguments = tokens[index..]
      @index = tokens.length
      arguments
    end

    def definition
      parameters = Spoon.parse_parameters(take, type_names)
      return_types = types(body: true)
      code = take
      error('Function body must be a code array') unless code.is_a?(Array)
      node(:definition, parameters: parameters, return_types: return_types, code: code)
    end

    def expression(minimum = 0, stop_colon = false, left: nil, seed: nil, defer_postfix: false)
      unless left
        token = peek
        error('Missing expression') if at_end?
        if syntax_operator?(token) && token == '~'
          take
          name = take
          left = node(:syntax_call, name: name, operand: expression(PRECEDENCE['~'], stop_colon))
        elsif token_in?(token, PREFIX)
          take
          left = node(:unary, operator: token, operand: expression(PRECEDENCE[token], stop_colon))
        elsif token == 'def'
          take
          left = definition
        elsif token_in?(token, OPERATORS) || syntax_operator?(token)
          error('Operator requires an operand') unless seed && token != ':'
          left = seed
        else
          left = node(:value, source: take, quoted: false)
        end
      end
      until at_end?
        operator = peek
        break if operator == ':' && stop_colon
        if syntax_operator?(operator) && operator == '^'
          break if PRECEDENCE['^'] < minimum || defer_postfix && PRECEDENCE['^'] == minimum
          take
          left = node(:syntax_call, name: take, operand: left)
          next
        end
        if operator.is_a?(Array) || operator.is_a?(Hash)
          left = node(:call, receiver: left, arguments: [take], apply: false, direct: true)
          next
        end
        if token_in?(operator, SCOPES) || ((kind?(left, :path, :call) || kind?(left, :value) && left[:source].is_a?(String)) && !token_in?(operator, OPERATORS))
          left = path(left)
          next
        end
        error("Expected operator; found #{operator.inspect}") unless token_in?(operator, PRECEDENCE)
        rank = PRECEDENCE[operator]
        break if rank < minimum
        take
        case operator
        when '='
          error('Assignment requires a reference') unless kind?(left, :path)
          reuse = syntax_operator?(peek) && peek == '^' || token_in?(peek, OPERATORS - PREFIX - ['def', ':', '::'].to_set)
          right = expression(rank, stop_colon, seed: node(:left_value))
          left = node(:assignment, target: left, value: right, reuse: reuse)
        when '=>'
          left = node(:right_assignment, value: left, target: Spoon.parse_target(take, type_names))
        when '=>>'
          left = node(:expansion, value: left, parameters: Spoon.parse_parameters(take, type_names))
        when 'each', 'map', 'filter'
          mode = take
          error('Loop operator requires => or =>>') unless ['=>', '=>>'].include?(mode)
          target = mode == '=>' ? Spoon.parse_target(take, type_names) : Spoon.parse_parameters(take, type_names)
          code = take
          error('Expected loop code') unless code.is_a?(Array)
          left = node(:loop, operator: operator, source: left, mode: mode, target: target, code: code)
        when '?'
          yes = expression(rank, true)
          error('Missing : in conditional') unless take == ':'
          left = node(:choice, condition: left, yes: yes, no: expression(rank, stop_colon))
        when '@@', '@@*'
          target = take
          if !(target.is_a?(String) || target.is_a?(Array)) || target.is_a?(String) && (token_in?(target, OPERATORS | SCOPES) || target.include?('.'))
            error('Expected a method name or function command')
          end
          left = node(:receiver_call, receiver: left, target: target, arguments: call_arguments, apply: operator == '@@*')
        when '@', '@*'
          left = node(:call, receiver: left, arguments: call_arguments, apply: operator == '@*', direct: false)
        when '??'
          left = Spoon.parse_branches(raw_tail(rank, stop_colon), left)
        when 'is_a'
          if token_in?(peek, [':', '::']) || peek.is_a?(Array) && token_in?(peek[0], [':', '::'])
            error('is_a requires evaluated type values')
          end
          left = node(:type_check, value: left, types: expression(rank + 1, stop_colon))
        when *COMPARISONS.to_a
          error('Parenthesize a spaceship comparison') if kind?(left, :binary) && left[:operator] == '<=>'
          operands, operators = [left, expression(rank + 1, stop_colon)], [operator]
          while token_in?(peek, COMPARISONS)
            operators << take
            operands << expression(rank + 1, stop_colon)
          end
          left = node(:comparison, operands: operands, operators: operators)
        when '<=>'
          error('Parenthesize a spaceship comparison') if kind?(left, :comparison) || kind?(left, :binary) && left[:operator] == '<=>'
          left = node(:binary, operator: operator, left: left, right: expression(rank + 1, stop_colon))
        when *PREFIX.to_a
          error('Prefix operator after a value')
        else
          left = node(:binary, operator: operator, left: left, right: expression(rank, stop_colon, defer_postfix: true))
        end
      end
      left
    end
  end

  def self.parse_target(tokens, type_names = nil)
    parser = Parser.new(tokens, type_names)
    name = parser.take
    parser.error('Expected a variable name') unless name.is_a?(String)
    target = parser.path(ast(:name, value: name))
    parser.finish
    target
  end

  def self.parse_parameters(tokens, type_names = nil)
    parser = Parser.new(tokens, type_names)
    result, names, state = [], Set.new, nil
    until parser.at_end?
      option = parser.take if token_in?(parser.peek, ['*', '**'])
      name = parser.take
      parser.error('Expected a parameter name') unless name.is_a?(String) && !token_in?(name, Parser::OPERATORS | Parser::SCOPES)
      parser.error('Duplicate parameter: ' + name) if names.include?(name)
      parser.error('Invalid variadic parameter order') if state == '**' || state == '*' && option != '**'
      names << name
      types = parser.types
      has_default = parser.peek == '='
      default = nil
      if has_default
        parser.take
        default = parser.take
      end
      result << Parameter.new(name, types, has_default, default, option)
      state = option if option
      option = nil
    end
    result
  end

  def self.parse_branches(tokens, initial = nil)
    parser, branches, condition = Parser.new(tokens), [], initial
    loop do
      unless condition
        expression_parser = Parser.new(parser.take)
        condition = expression_parser.expression(seed: ast(:previous))
        expression_parser.finish
      end
      code = parser.take
      parser.error('Expected branch code') unless code.is_a?(Array)
      branches << [condition, code]
      break if parser.at_end?
      marker = parser.take
      if marker == 'else'
        code = parser.take
        parser.error('Expected branch code') unless code.is_a?(Array)
        branches << [ast(:value, source: true, quoted: false), code]
        parser.finish
        break
      end
      parser.error('Expected elif or else') unless marker == 'elif'
      condition = nil
    end
    ast(:branches, branches: branches)
  end

  class ArrayValue < Array
    attr_accessor :constraint, :locked, :type_object
    def initialize(items = [])
      super(items)
      @constraint, @locked, @type_object = nil, false, nil
    end
  end

  class ObjectValue < Hash
    attr_accessor :constraint, :locked, :type_object
    def initialize(items = {})
      super()
      update(items)
      @constraint, @locked, @type_object = nil, false, nil
    end
  end

  class Namespace
    attr_accessor :parent, :values, :constraints, :locked, :type_object, :document, :location, :interpreter, :builtin_values
    def initialize(parent = nil)
      @parent, @values, @constraints, @locked = parent, {}, {}, false
    end

    def initialize_copy(other)
      super
      @values = other.values.dup
      @constraints = other.constraints.dup
    end

    def find(name)
      scope = self
      while scope
        return scope if scope.values.key?(name)
        scope = scope.parent
      end
      nil
    end

    def global_scope
      scope = self
      scope = scope.parent while scope.parent
      scope
    end
  end

  Context = Struct.new(:scope, :previous, :error, :in_function, :loop_depth, :document, :compiled, keyword_init: true) do
    def with(**updates)
      copy = dup
      updates.each { |key, value| copy[key] = value }
      copy
    end
  end
  Reference = Struct.new(:owner, :key, :mode, :types)
  Immediate = Struct.new(:value)
  Native = Struct.new(:value)
  Instance = Struct.new(:type_object, :payload)

  class TypeValue
    attr_accessor :name, :base, :members, :operations, :builtin, :locked, :module_name
    def initialize(name)
      @name, @members, @operations, @builtin, @locked = name, ObjectValue.new, {}, false, false
    end
    def root = builtin || base.nil? ? self : base.root
  end

  class ControlSignal < Exception
    attr_reader :value
    def initialize(value) = @value = value
  end
  class ReturnSignal < ControlSignal; end
  class BreakSignal < ControlSignal; end
  class ContinueSignal < ControlSignal; end

  class IteratorValue
    attr_reader :factory
    def initialize(iterator, factory = nil)
      @iterator, @factory, @done = iterator, factory, false
    end
    def next
      Spoon.fail('StopIteration', 'Iterator exhausted') if @done
      @iterator.next
    rescue StopIteration
      @done = true
      Spoon.fail('StopIteration', 'Iterator exhausted')
    end
  end

  module ReferenceIdentity
    def ==(other) = equal?(other)
    def eql?(other) = equal?(other)
    def hash = object_id.hash
  end

  Native.include(ReferenceIdentity)

  Function = Struct.new(:definition, :closure, :document, :interpreter, :compiled) do
    include ReferenceIdentity
    def parameters = definition[:parameters]
  end
  PartialFactory = Struct.new(:target, :parameters, :closure) do
    include ReferenceIdentity
  end
  PartialFunction = Struct.new(:target, :fixed) do
    include ReferenceIdentity
    def parameters = target.parameters.reject { |parameter| fixed.key?(parameter.name) }
  end
  BoundFunction = Struct.new(:target, :receiver) do
    include ReferenceIdentity
    def parameters
      items = target.respond_to?(:parameters) ? target.parameters : nil
      return nil unless items
      !items.empty? && !items[0].option ? items.drop(1) : items
    end
  end

  MethodFunction = Struct.new(:type_name, :name) do
    include ReferenceIdentity
    def vm_call(vm, arguments, keywords, context)
      values = Spoon.bind_method([['self'], *METHOD_SIGNATURES.fetch(type_name).fetch(name)], arguments, keywords)
      actual = vm.value_type(values[0])
      actual = actual.base while actual && !actual.equal?(vm.types[type_name])
      Spoon.fail('TypeError', 'Expected ' + type_name + ' receiver') unless actual
      vm.builtin_method(type_name, name, values, context)
    end
  end

  def self.bind_method(specification, arguments, keywords)
    remaining, values, position = keywords.dup, [], 0
    specification.each do |parameter|
      name = parameter[0]
      if name.start_with?('*')
        values.concat(arguments.drop(position))
        position = arguments.length
        break
      end
      if position < arguments.length
        fail('TypeError', 'Argument supplied twice: ' + name) if remaining.key?(name)
        value = arguments[position]
        position += 1
      elsif remaining.key?(name)
        value = remaining.delete(name)
      elsif parameter.length == 2
        value = parameter[1]
      else
        fail('TypeError', 'Missing argument: ' + name)
      end
      values << value
    end
    fail('TypeError', 'Unexpected arguments') if position < arguments.length || !remaining.empty?
    values.pop while values[-1].equal?(OMITTED)
    values
  end

  class BinaryValue
    attr_reader :data
    def initialize(data = '') = @data = data.b.dup.freeze
    def length = data.bytesize
    def empty? = data.empty?
  end

  def self.kind(value)
    return value.type_object.name if value.respond_to?(:type_object) && value.type_object
    case value
    when nil then 'null'
    when true, false then 'boolean'
    when Integer, Float then 'number'
    when String then 'string'
    when Array then 'array'
    when Hash then 'object'
    when BinaryValue then 'binary'
    when Namespace then 'namespace'
    when TypeValue then 'type'
    when Native then 'native'
    when IteratorValue then 'iterator'
    when Function, PartialFactory, PartialFunction, BoundFunction then 'function'
    else
      return 'stream' if value.respond_to?(:spoon_stream?)
      return 'function' if value.respond_to?(:vm_call)
      'unknown'
    end
  end

  def self.integer(value)
    unless value.is_a?(Integer) || value.is_a?(Float) && value.finite? && value.to_i == value
      fail('TypeError', 'An integer number is required')
    end
    value.to_i
  end

  def self.boolean(value)
    fail('TypeError', 'A condition must be boolean') unless value.equal?(true) || value.equal?(false)
    value
  end

  def self.truncate_number(value)
    fail('TypeError', 'Expected number') unless kind(value) == 'number'
    fail('ValueError', 'Cannot truncate nonfinite number') if value.is_a?(Float) && !value.finite?
    value.truncate
  end

  def self.compatible?(left, right)
    first = left.respond_to?(:type_object) && left.type_object
    second = right.respond_to?(:type_object) && right.type_object
    return first.root.equal?(second.root) if first && second
    return first.root.base.nil? && first.root.name == kind(right) if first
    return second.root.base.nil? && second.root.name == kind(left) if second
    kind(left) == kind(right)
  end

  def self.equal(left, right, active = Set.new)
    fail('TypeError', 'Cannot compare different types') unless compatible?(left, right)
    left = left.payload if left.is_a?(Instance)
    right = right.payload if right.is_a?(Instance)
    return left.equal?(right) if kind(left) == 'function'
    return left.data == right.data if left.is_a?(BinaryValue)
    return left == right unless left.is_a?(Array) || left.is_a?(Hash)
    pair = [left.object_id, right.object_id]
    fail('ValueError', 'Cyclic content comparison is unsupported') if active.include?(pair)
    active.add(pair)
    begin
      return false unless left.length == right.length
      if left.is_a?(Hash)
        left.keys.to_set == right.keys.to_set && left.all? { |key, item| equal(item, right[key], active) }
      else
        left.each_index.all? { |index| equal(left[index], right[index], active) }
      end
    ensure
      active.delete(pair)
    end
  end

  def self.order(left, right)
    fail('TypeError', 'Cannot compare different types') unless compatible?(left, right)
    left = left.payload if left.is_a?(Instance)
    right = right.payload if right.is_a?(Instance)
    if left.is_a?(Array)
      [left.length, right.length].min.times do |index|
        return order(left[index], right[index]) unless equal(left[index], right[index])
      end
      return left.length <=> right.length
    end
    fail('TypeError', 'This type has no ordering') unless %w[number string].include?(kind(left))
    return 0 if left.is_a?(Float) && left.nan? || right.is_a?(Float) && right.nan?
    left <=> right
  end

  def self.spaceship(left, right)
    return nil unless kind(left) == kind(right) && %w[number string array].include?(kind(left))
    if left.is_a?(Array)
      [left.length, right.length].min.times do |index|
        comparison = spaceship(left[index], right[index])
        return comparison unless comparison == 0
      end
      return left.length <=> right.length
    end
    left <=> right
  end

  def self.contains(container, item)
    container = container.payload if container.is_a?(Instance)
    case container
    when Array then container.any? { |value| equal(item, value) }
    when Hash
      fail('TypeError', 'Object keys must be strings') unless item.is_a?(String)
      container.key?(item)
    when String, BinaryValue
      fail('TypeError', 'Membership requires matching types') unless kind(container) == kind(item)
      container.is_a?(BinaryValue) ? container.data.include?(item.data) : container.include?(item)
    else
      fail('TypeError', 'This type does not support membership')
    end
  end

  def self.literal(value, memo = {})
    return scalar_text(value).freeze if value.is_a?(String)
    return value unless value.is_a?(Array) || value.is_a?(Hash)
    return memo[value.object_id] if memo.key?(value.object_id)
    copy = value.is_a?(Array) ? ArrayValue.new : ObjectValue.new
    memo[value.object_id] = copy
    if value.is_a?(Array)
      value.each { |item| copy << literal(item, memo) }
    else
      value.each { |key, item| copy[scalar_text(key)] = literal(item, memo) }
    end
    if value.respond_to?(:constraint)
      copy.constraint, copy.locked, copy.type_object = value.constraint, value.locked, value.type_object
    end
    copy
  end

  OMITTED = Object.new.freeze
  METHOD_SIGNATURES = {
    "null" => {
      "to_string" => [["*options"]],
      "copy" => [],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
    },
    "boolean" => {
      "to_string" => [["*options"]],
      "copy" => [],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
      "to_number" => [],
    },
    "number" => {
      "to_string" => [["fmt", OMITTED]],
      "copy" => [],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
      "round" => [["precision", 0], ["mode", "half_away_from_zero"]],
      "int" => [],
      "abs" => [],
      "to_binary" => [["*options"]],
    },
    "string" => {
      "to_string" => [["*options"]],
      "copy" => [],
      "length" => [],
      "is_empty" => [],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
      "to_iterator" => [],
      "is_reiterable" => [],
      "to_array" => [],
      "to_binary" => [["*options"]],
      "to_number" => [["fmt", OMITTED]],
      "normalize" => [["form", "NFC"]],
      "encode" => [["encoding", "unicode_escape"]],
      "decode" => [["encoding", "unicode_escape"]],
      "get" => [["index"], ["default", nil]],
      "index" => [["sub"], ["position", 0]],
      "index_last" => [["sub"], ["position", nil]],
      "find" => [["sub"], ["position", 0]],
      "count" => [["sub"]],
      "slice" => [["start", nil], ["end", nil], ["step", 1]],
      "reverse" => [],
      "repeat" => [["count"]],
      "chunk" => [["size"], ["padding", OMITTED]],
      "chunk_exact" => [["size"]],
      "starts_with" => [["prefix"], ["position", 0]],
      "ends_with" => [["suffix"], ["end_position", nil]],
      "trim" => [["chars", nil]],
      "trim_start" => [["chars", nil]],
      "trim_end" => [["chars", nil]],
      "remove_prefix" => [["prefix"]],
      "remove_suffix" => [["suffix"]],
      "replace" => [["old"], ["new"], ["count", nil]],
      "split" => [["separator"], ["maxsplit", nil]],
      "split_last" => [["separator"], ["maxsplit", nil]],
      "partition" => [["separator"]],
      "partition_last" => [["separator"]],
      "pad_start" => [["width"], ["fillchar", nil]],
      "pad_end" => [["width"], ["fillchar", nil]],
      "center" => [["width"], ["fillchar", nil]],
      "lower" => [],
      "upper" => [],
    },
    "binary" => {
      "to_string" => [["encoding", "byte_escape"]],
      "copy" => [],
      "length" => [],
      "is_empty" => [],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
      "to_iterator" => [],
      "is_reiterable" => [],
      "to_array" => [],
      "to_number" => [["*options"]],
      "get" => [["index"], ["default", nil]],
      "index" => [["sub"], ["position", 0]],
      "index_last" => [["sub"], ["position", nil]],
      "find" => [["sub"], ["position", 0]],
      "count" => [["sub"]],
      "slice" => [["start", nil], ["end", nil], ["step", 1]],
      "reverse" => [],
      "repeat" => [["count"]],
      "chunk" => [["size"], ["padding", OMITTED]],
      "chunk_exact" => [["size"]],
      "starts_with" => [["prefix"], ["position", 0]],
      "ends_with" => [["suffix"], ["end_position", nil]],
      "trim" => [["chars", nil]],
      "trim_start" => [["chars", nil]],
      "trim_end" => [["chars", nil]],
      "remove_prefix" => [["prefix"]],
      "remove_suffix" => [["suffix"]],
      "replace" => [["old"], ["new"], ["count", nil]],
      "split" => [["separator"], ["maxsplit", nil]],
      "split_last" => [["separator"], ["maxsplit", nil]],
      "partition" => [["separator"]],
      "partition_last" => [["separator"]],
      "pad_start" => [["width"], ["fillchar", nil]],
      "pad_end" => [["width"], ["fillchar", nil]],
      "center" => [["width"], ["fillchar", nil]],
      "lower" => [],
      "upper" => [],
    },
    "array" => {
      "to_string" => [["*options"]],
      "copy" => [],
      "length" => [],
      "is_empty" => [],
      "set_type" => [["*types"]],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
      "to_iterator" => [],
      "is_reiterable" => [],
      "to_object" => [],
      "get" => [["index"], ["default", nil]],
      "index" => [["value"], ["position", 0]],
      "index_last" => [["value"], ["position", nil]],
      "find" => [["value"], ["position", 0]],
      "count" => [["value"]],
      "slice" => [["start", nil], ["end", nil], ["step", 1]],
      "reverse" => [],
      "repeat" => [["count"]],
      "chunk" => [["size"], ["padding", OMITTED]],
      "chunk_exact" => [["size"]],
      "sort" => [["compare", OMITTED]],
      "map" => [["callback"]],
      "filter" => [["callback"]],
      "each" => [["callback"]],
      "join" => [["separator", ""]],
      "push" => [["value"]],
      "insert" => [["value"], ["index", 0]],
      "remove" => [["index", 0]],
      "extend" => [["other"], ["index", nil]],
      "delete" => [["start", nil], ["end", nil]],
      "pop" => [],
      "clear" => [],
      "sum" => [],
      "min" => [],
      "max" => [],
    },
    "object" => {
      "to_string" => [["*options"]],
      "copy" => [],
      "length" => [],
      "is_empty" => [],
      "set_type" => [["*types"]],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
      "to_iterator" => [],
      "is_reiterable" => [],
      "to_array" => [],
      "get" => [["key"], ["default", nil]],
      "has_key" => [["key"]],
      "set_default" => [["key"], ["value"]],
      "remove" => [["key"], ["default", nil]],
      "delete" => [["key"]],
      "update" => [["iterable"]],
      "keys_equal" => [["other"]],
      "is_subset" => [["other"]],
      "is_superset" => [["other"]],
      "is_disjoint" => [["other"]],
      "union" => [["*others"]],
      "union_update" => [["*others"]],
      "intersection" => [["*others"]],
      "intersection_update" => [["*others"]],
      "difference" => [["*others"]],
      "difference_update" => [["*others"]],
      "symmetric_difference" => [["other"]],
      "symmetric_difference_update" => [["other"]],
      "keys" => [],
      "values" => [],
      "items" => [],
      "clear" => [],
    },
    "namespace" => {
      "to_string" => [["*options"]],
      "copy" => [],
      "length" => [],
      "set_type" => [["*types"]],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
      "to_iterator" => [],
      "is_reiterable" => [],
      "to_array" => [],
      "to_object" => [],
    },
    "function" => {
      "to_string" => [["*options"]],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
    },
    "type" => {
      "to_string" => [["*options"]],
      "copy" => [],
      "set_type" => [["type_spec"]],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
    },
    "native" => {
      "to_string" => [["*options"]],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
      "can_convert" => [["*types"]],
      "is_array" => [],
      "is_object" => [],
      "is_callable" => [],
      "to_spoon" => [],
      "to_iterator" => [],
    },
    "iterator" => {
      "to_string" => [["*options"]],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
      "to_iterator" => [],
      "is_reiterable" => [],
      "to_array" => [],
      "to_object" => [],
      "next" => [],
    },
    "stream" => {
      "to_string" => [["*options"]],
      "init" => [["*values"]],
      "init_type" => [],
      "to_json_code" => [["serialize", true]],
      "to_iterator" => [],
      "to_array" => [],
      "read" => [["size", -1]],
      "read_line" => [["size", -1]],
      "write" => [["data"]],
      "write_all" => [["data"]],
      "seek" => [["offset"]],
      "truncate" => [["size"]],
      "read_all" => [],
      "flush" => [],
      "tell" => [],
      "is_closed" => [],
      "is_readable" => [],
      "is_writable" => [],
      "is_seekable" => [],
    },
  }.freeze

  class Interpreter
    SYNTAX = (%w[binder bind bind_apply unbind_receiver // !! compile exec eval run : :: throw print printf sprintf format %% if return break continue callable pos neg not inv int abs range zip product deepcopy delete spoon native_import native_eval native_callback for while try type input confirm alert json_parse json_stringify json_serialize environ require import file_request file_read file_write file_open file_close] + ['']).to_set.freeze
    TYPE_INFO = {'type_name' => :name, 'base_type' => :base, 'root_type' => :root}.freeze
    attr_accessor :context, :compile_default, :module_name, :types, :initializations, :json_active
    attr_reader :syntax, :host, :native_modules

    def initialize(stdin: $stdin, stdout: $stdout, stderr: $stderr, prompt: nil, confirm: nil, alert: nil, host: nil)
      @stdin, @stdout, @stderr = stdin, stdout, stderr
      @prompt = prompt || ->(message) { @stdout.print(message); @stdin.gets&.chomp }
      @confirm = confirm || ->(message) { %w[y yes].include?(@prompt.call(message + ' [y/N] ').to_s.downcase) }
      @alert = alert || ->(message) { @stdout.puts(message) }
      @context = Context.new(scope: Namespace.new, previous: nil, error: nil, in_function: false, loop_depth: 0)
      @syntax, @types, @compile_default = SYNTAX.dup, {}, false
      @native_modules, @initializations, @json_active = {}, {}, Set.new
      @execution_lock = Monitor.new
      @host = host || Host.new(self)
      @host.attach(self)
      @execution_lock = @host.state.execution_lock if @host.respond_to?(:state)
      install_types
      @context.scope.values['io'] = ObjectValue.new({'stdin' => StandardStream.new(self, @stdin, 'stdin'), 'stdout' => StandardStream.new(self, @stdout, 'stdout'), 'stderr' => StandardStream.new(self, @stderr, 'stderr')})
      @context.scope.values['gettext'] = evaluate(['def', ['message', ':', 'string'], ':', 'string', [['message']]], @context)
      @context.scope.values['gettext'].compiled = {}
      @context.scope.builtin_values = @context.scope.values.dup
    end

    def fail(name, message) = Spoon.fail(name, message)
    def kind(value) = Spoon.kind(value)
    def integer(value) = Spoon.integer(value)
    def boolean(value) = Spoon.boolean(value)
    def value_type(value) = value.respond_to?(:type_object) && value.type_object || types[kind(value)]

    def operation(operator, arguments, ctx = context)
      unless %w[in not_in is is_not ?. ?.. ?...].include?(operator)
        if arguments.length == 2 && !value_type(arguments[0]).root.equal?(value_type(arguments[1]).root)
          fail('TypeError', 'Operands must have the same type')
        end
      end
      if %w[is is_not].include?(operator)
        fail('TypeError', 'Identity requires reference values') if arguments.any? { |item| %w[null boolean number string].include?(kind(item)) }
        result = arguments[0].equal?(arguments[1])
        return operator == 'is' ? result : !result
      end
      if %w[in not_in].include?(operator)
        type = value_type(arguments[1])
        fail('TypeError', 'Membership unsupported') unless type&.operations&.key?('in')
        result = type.operations['in'].call(arguments[1], arguments[0])
        return operator == 'in' ? result : !result
      end
      return exists(arguments[0], arguments[1], operator[1..], ctx) if %w[?. ?.. ?...].include?(operator)
      type = value_type(arguments[0])
      return call(type.members[operator], arguments, {}, ctx) if type && type.members.key?(operator)
      fail('TypeError', "#{kind(arguments[0])} does not support #{operator}") unless operator == '<=>' || type&.operations&.key?(operator)
      operands = arguments.map { |item| item.is_a?(Instance) ? item.payload : item }
      result = operator == '<=>' ? Spoon.spaceship(*operands) : type.operations[operator].call(*operands)
      fail('ValueError', 'Complex numbers are unsupported') if result.is_a?(Complex)
      result = result.to_f if result.is_a?(Rational)
      return ArrayValue.new(result) if result.is_a?(Array) && !result.is_a?(ArrayValue)
      return ObjectValue.new.merge(result) if result.is_a?(Hash) && !result.is_a?(ObjectValue)
      result
    end

    def exists(value, key, mode, ctx = context)
      member(value, key, mode, ctx)
      true
    rescue SpoonError => error
      return false if %w[KeyError IndexError].include?(error.name)
      raise
    end

    def install_types
      %w[null boolean number string array object binary function type namespace iterator stream native].each do |name|
        type = TypeValue.new(name)
        type.builtin = true
        type.operations['=='] = ->(left, right) { Spoon.equal(left, right) }
        type.operations['!='] = ->(left, right) { !Spoon.equal(left, right) }
        METHOD_SIGNATURES.fetch(name, {}).each_key { |method| type.members[method] = MethodFunction.new(name, method) }
        type.members['init'] = InitializationHook.new(type)
        type.members['init_type'] = InitializationHook.new(type, type: true)
        types[name] = type
      end
      %w[number string array].each do |name|
        %w[< <= > >=].each do |operator|
          types[name].operations[operator] = lambda do |left, right|
            if name == 'number' && (left.is_a?(Float) && left.nan? || right.is_a?(Float) && right.nan?)
              false
            else
              Spoon.order(left, right).public_send(operator, 0)
            end
          end
        end
      end
      %w[array object string binary].each { |name| types[name].operations['in'] = ->(value, item) { Spoon.contains(value, item) } }
      types['boolean'].operations['!'] = ->(value) { !value }
      types['number'].operations['~'] = ->(value) { ~integer(value) }
      %w[+ - *].each { |operator| types['number'].operations[operator] = ->(left, right) { left.public_send(operator, right) } }
      types['number'].operations['**'] = lambda do |left, right|
        fail('ZeroDivisionError', 'Zero cannot be raised to a negative power') if left == 0 && right < 0
        fail('ValueError', 'A negative base requires an integer exponent') if left < 0 && right.is_a?(Float) && right.finite? && right != right.to_i
        left ** right
      end
      types['number'].operations['/'] = ->(left, right) { fail('ZeroDivisionError', 'division by zero') if right == 0; left.fdiv(right) }
      types['number'].operations[':/'] = ->(left, right) { left.div(right) }
      types['number'].operations[':%'] = ->(left, right) { left % right }
      types['number'].operations['%'] = ->(left, right) { left.remainder(right) }
      %w[<< >> & | ^].each do |operator|
        types['number'].operations[operator] = lambda do |left, right|
          first, second = integer(left), integer(right)
          fail('ValueError', 'Negative shift count') if %w[<< >>].include?(operator) && second < 0
          first.public_send(operator, second)
        end
      end
      {'|' => 'union', '&' => 'intersection', '-' => 'difference', '^' => 'symmetric_difference'}.each do |operator, name|
        types['object'].operations[operator] = ->(left, right) { object_method(left, name, [right], context) }
      end
      %w[< <= > >=].each do |operator|
        types['object'].operations[operator] = ->(left, right) { left.keys.to_set.public_send(operator, right.keys.to_set) }
      end
      types['string'].operations['+'] = ->(left, right) { (left + right).freeze }
      types['array'].operations['+'] = ->(left, right) { ArrayValue.new(left + right) }
      context.scope.values.merge!(types)
      syntax.subtract(types.keys)
      syntax.add('type')
    end

    def exec(source, label = '<source>')
      synchronize do
        document = Reader.new(source, label).read
        context.document = document
        context.scope.document = document
        context.scope.location = label.start_with?('http://', 'https://') ? label : File.expand_path(label) unless label.start_with?('<')
        json_evaluate(document.value, context)
      end
    end

    def exec_code(source, label = '<source>')
      synchronize do
        document = Reader.new(source, label).read
        evaluate(document.value, context.with(document: document))
      end
    end

    def command(source, label = '<command>')
      synchronize { context.previous = exec_code(source, label) }
    end

    def synchronize(&block) = @execution_lock.synchronize(&block)
    def eval(value, ctx = context) = synchronize { evaluate(value, ctx) }
    def run(*code) = synchronize { sequence(code, context) }
    def drain = host.drain

    def json_evaluate(value, ctx)
      if value.is_a?(Array)
        return evaluate(value, ctx) if ['spoon', ':'].include?(value[0])
        return ArrayValue.new(value.map { |item| json_evaluate(item, ctx) })
      end
      if value.is_a?(Hash)
        return ObjectValue.new(value.transform_values { |item| json_evaluate(item, ctx) })
      end
      value
    end

    def evaluate(value, ctx)
      return value.value if value.is_a?(Immediate)
      if value.is_a?(Array)
        return command_value(value, ctx) if value[0].is_a?(String)
        return ArrayValue.new(value.map { |item| evaluate(item, ctx) })
      end
      if value.is_a?(Hash)
        fail('TypeError', 'Object keys must be strings') unless value.keys.all? { |key| key.is_a?(String) }
        return ObjectValue.new(value.to_h { |key, item| [Spoon.scalar_text(key), evaluate(item, ctx)] })
      end
      value.is_a?(String) ? Spoon.scalar_text(value).freeze : value
    rescue SpoonError => error
      if ctx.document && (span = ctx.document.spans[value])
        error.locations << ctx.document.report(*span)
      end
      raise
    rescue ParseError, JSON5DecodeError => error
      fail('SyntaxError', error.message)
    rescue ArgumentError, TypeError, IndexError, KeyError, ZeroDivisionError, RangeError => error
      fail(error.class.name.split('::').last, error.message)
    end

    def sequence(code, ctx)
      fail('TypeError', 'Expected code array') unless code.is_a?(Array)
      code.each do |statement|
        host.check_cancelled
        ctx.previous = evaluate(statement, ctx)
      end
      ctx.previous
    end

    def atom(value, ctx)
      return value.value if value.is_a?(Immediate)
      return read(value, ctx) if value.is_a?(Reference)
      value.is_a?(AST) ? node(value, ctx) : evaluate(value, ctx)
    end

    def command_value(command, ctx)
      return [] if command.empty?
      head, *arguments = command
      return syntax_call(head, arguments, ctx) if syntax.include?(head) && ![':', '::'].include?(head)
      owner = ctx.scope.find(head)
      exported = owner && owner.values[head]
      return exported.vm_call(self, arguments, {}, ctx) if exported.is_a?(ExportFunction) && exported.syntax
      key = [command.object_id, types.keys]
      cached = ctx.compiled && ctx.compiled[key]
      if cached && cached[0].equal?(command)
        tree = cached[1]
      else
        tree = Parser.new(command, types.keys).command
        ctx.compiled[key] = [command, tree] if ctx.compiled
      end
      node(tree, ctx)
    end

    def expression(arguments, ctx)
      fail('SyntaxError', 'Expected an expression') if arguments.empty?
      parser = Parser.new(arguments, types.keys)
      tree = parser.expression(seed: Spoon.ast(:previous))
      parser.finish
      node(tree, ctx)
    end

    def node(tree, ctx, left_value = nil)
      evaluate_node(tree, ctx, left_value)
    rescue SpoonError
      raise
    rescue ParseError => error
      fail('SyntaxError', error.message)
    rescue ArgumentError, TypeError, IndexError, KeyError, ZeroDivisionError, RangeError => error
      fail(error.class.name.split('::').last, error.message)
    end

    def evaluate_node(tree, ctx, left_value)
      case tree.kind
      when :value
        tree[:quoted] ? Spoon.literal(tree[:source]) : evaluate(tree[:source], ctx)
      when :previous then ctx.previous
      when :left_value then left_value
      when :path then atom(reference(tree, ctx), ctx)
      when :assignment
        target = reference(tree[:target], ctx, assignment: true)
        initial = tree[:reuse] ? read(target, ctx) : nil
        value = node(tree[:value], ctx, initial)
        write(target, value, ctx)
      when :right_assignment
        value = node(tree[:value], ctx, left_value)
        write(reference(tree[:target], ctx, assignment: true), value, ctx)
      when :expansion
        value = node(tree[:value], ctx, left_value)
        expand(tree[:parameters], value, ctx)
        value
      when :unary then operation(tree[:operator], [node(tree[:operand], ctx, left_value)], ctx)
      when :syntax_call
        owner = ctx.scope.find(tree[:name])
        exported = owner && owner.values[tree[:name]]
        fail('NameError', 'Unknown syntax function: ' + tree[:name]) unless syntax.include?(tree[:name]) || exported.is_a?(ExportFunction) && exported.syntax
        operand = node(tree[:operand], ctx, left_value)
        argument = %w[exec eval run].include?(tree[:name]) ? operand : Immediate.new(operand)
        command_value([tree[:name], argument], ctx)
      when :binary
        left = node(tree[:left], ctx, left_value)
        if tree[:operator] == '&&'
          return false unless boolean(left)
          return boolean(node(tree[:right], ctx, left_value))
        elsif tree[:operator] == '||'
          return true if boolean(left)
          return boolean(node(tree[:right], ctx, left_value))
        end
        operation(tree[:operator], [left, node(tree[:right], ctx, left_value)], ctx)
      when :comparison
        left = node(tree[:operands][0], ctx, left_value)
        tree[:operators].each_with_index do |operator, index|
          right = node(tree[:operands][index + 1], ctx, left_value)
          return false unless boolean(operation(operator, [left, right], ctx))
          left = right
        end
        true
      when :choice
        node(boolean(node(tree[:condition], ctx, left_value)) ? tree[:yes] : tree[:no], ctx, left_value)
      when :definition
        fail('TypeError', 'Return type inference is not allowed') if tree[:return_types].any? { |spec| spec[0] == 'auto' }
        parameters = tree[:parameters].map do |parameter|
          copy = parameter.dup
          copy.default = Immediate.new(evaluate(parameter.default, ctx)) if parameter.has_default
          copy
        end
        definition = Spoon.ast(:definition, **tree.fields.merge(parameters: parameters))
        function = Function.new(definition, ctx.scope, ctx.document, self, nil)
        compile_default ? compile_function(function) : function
      when :call
        callable = node(tree[:receiver], ctx, left_value)
        fail('TypeError', 'Expected a callable value') unless callable?(callable)
        if tree[:direct]
          values = tree[:arguments][0]
          if values.is_a?(Hash)
            args, kwargs = [], values.transform_values { |value| evaluate(value, ctx) }
          else
            args, kwargs = values.map { |value| evaluate(value, ctx) }, {}
          end
        elsif tree[:apply]
          args, kwargs = apply_arguments(tree[:arguments], ctx)
        else
          args, kwargs = tree[:arguments].map { |value| evaluate(value, ctx) }, {}
        end
        call(callable, args, kwargs, ctx)
      when :receiver_call
        receiver = node(tree[:receiver], ctx, left_value)
        target = tree[:target]
        function = target.is_a?(Array) ? evaluate(target, ctx) : read(Reference.new(receiver, target, '.', nil), ctx)
        fail('TypeError', 'Expected a callable value') unless callable?(function)
        args, kwargs = tree[:apply] ? apply_arguments(tree[:arguments], ctx) : [tree[:arguments].map { |value| evaluate(value, ctx) }, {}]
        call(function, target.is_a?(Array) ? [receiver, *args] : args, kwargs, ctx)
      when :type_check
        value = node(tree[:value], ctx, left_value)
        targets = type_values(node(tree[:types], ctx, left_value), ctx)
        type = value_type(value)
        while type
          return true if targets.include?(type)
          break if type.builtin
          type = type.base
        end
        false
      when :branches
        tree[:branches].each { |condition, code| return sequence(code, ctx.with) if boolean(node(condition, ctx, left_value)) }
        ctx.previous
      when :loop
        loop_values(node(tree[:source], ctx, left_value), tree[:mode], tree[:target], tree[:code], ctx, tree[:operator])
      else
        raise "Unknown AST node: #{tree.kind}"
      end
    end

    def reference(tree, ctx, assignment: false)
      fail('SyntaxError', 'Expected a reference') unless tree.is_a?(AST) && tree.kind == :path
      fail('SyntaxError', 'Type annotations require an assignment target') if !assignment && !tree[:types].empty?
      root, steps = tree[:root], tree[:steps].dup
      if root.kind == :name
        name = root[:value]
        if %w[local outer global].include?(name)
          if steps.empty?
            fail('SyntaxError', 'A namespace cannot be assigned') if assignment
            return Immediate.new(name == 'local' ? ctx.scope : name == 'global' ? ctx.scope.global_scope : ctx.scope.parent)
          end
          _, raw = steps.shift
          key = evaluate(raw, ctx)
          fail('TypeError', 'Variable names must be strings') unless key.is_a?(String)
          scope = name == 'global' ? ctx.scope.global_scope : name == 'outer' ? ctx.scope.parent&.find(key) : ctx.scope
          fail('NameError', 'Undefined outer variable: ' + key) unless scope
          current = Reference.new(scope, key, 'variable', nil)
        elsif ['<>', '<!>', '<!!>'].include?(name)
          value = name == '<>' ? ctx.previous : ctx.error.nil? ? nil : name == '<!>' ? ctx.error.name : ctx.error.value
          current = Immediate.new(value)
        elsif name == 'native_global'
          current = Immediate.new(Native.new(host.native_global))
        else
          fail('TypeError', 'Variable name must be string') unless name.is_a?(String)
          owner = assignment && steps.empty? ? ctx.scope : ctx.scope.find(name) || ctx.scope
          current = Reference.new(owner, name, 'variable', nil)
        end
      else
        current = Immediate.new(node(root, ctx))
      end
      steps.each do |mode, raw|
        current = Reference.new(atom(current, ctx), evaluate(raw, ctx), mode, nil)
      end
      if current.is_a?(Reference)
        current.types = tree[:types]
      elsif assignment || !tree[:types].empty?
        fail('SyntaxError', 'Expected an assignment target')
      end
      current
    end

    def read(reference, ctx)
      return reference.owner if reference.mode == 'immediate'
      if reference.owner.is_a?(Namespace) && reference.mode == 'variable'
        scope = reference.owner.find(reference.key)
        return scope.values[reference.key] if scope
        return host.module_names[reference.key] if host.module_names.key?(reference.key)
        fail('NameError', "Undefined variable: #{reference.key}")
      end
      value = member(reference.owner, reference.key, reference.mode, ctx)
      native = native_value(reference.owner)
      bind_receiver = ['.', '..'].include?(reference.mode) && (native.nil? || reference.key == 'to_json_code') || reference.mode == '...' && !native.nil?
      if bind_receiver && callable?(value) && !value.is_a?(Native) && !value.is_a?(TypeValue) && !first_argument_fixed?(value)
        return BoundFunction.new(value, reference.owner)
      end
      value
    end

    def first_argument_fixed?(function)
      fixed = Set.new
      while function.is_a?(PartialFunction) || function.is_a?(PartialFactory) || function.is_a?(BoundFunction)
        return true if function.is_a?(BoundFunction)
        fixed.merge(function.fixed.keys) if function.is_a?(PartialFunction)
        function = function.target
      end
      parameters = function.respond_to?(:parameters) && function.parameters
      parameters && parameters[0] && fixed.include?(parameters[0].name)
    end

    def native_value(value)
      return value if value.is_a?(Native)
      value.is_a?(Instance) && value.payload.is_a?(Native) ? value.payload : nil
    end

    def write(reference, value, ctx)
      owner, key, mode = reference.owner, reference.key, reference.mode
      fail('TypeError', 'Type information is read-only') if mode == '.' && TYPE_INFO.key?(key)
      if (native = native_value(owner)) && mode != '...'
        return native_write(native, key, mode, value)
      end
      type = owner.respond_to?(:type_object) && owner.type_object
      if !['.', '...'].include?(mode) && type && type.members.key?('set_item')
        call(type.members['set_item'], [owner, key, value], {}, ctx)
        return value
      end
      if owner.is_a?(Namespace) && mode != '.'
        current = owner.values[key]
        if current.is_a?(TypeValue) && owner.equal?(owner.global_scope) && current.name == key && !current.equal?(value)
          fail('TypeError', 'Official type names are read-only')
        end
        fail('TypeError', 'Namespace is const') if owner.locked
        old = owner.constraints.fetch(key, [])
        fail('TypeError', 'Cannot assign const') if owner.values.key?(key) && old.any? { |spec| spec[0] == 'const' }
        declarations = reference.types && !reference.types.empty? ? reference.types : old
        resolved, changes = prepare_types(declarations, value, ctx)
        constraint = resolved.map { |spec| [spec[0]] }
        if reference.types && !reference.types.empty? && owner.values.key?(key) && old != constraint
          fail('TypeError', 'Cannot change an existing constraint')
        end
        commit_constraints(changes)
        owner.constraints[key], owner.values[key] = constraint, value
      elsif owner.is_a?(TypeValue)
        fail('TypeError', 'Type members are read-only') if TYPE_INFO.key?(key) || owner.builtin || owner.locked
        owner.members[key] = value
      elsif mode == '.' || mode == '...' && native
        fail('TypeError', 'Element type declarations require a constrained container') if native.nil? && reference.types && !reference.types.empty?
        fail('TypeError', 'Type members are read-only') unless type && type.base && !type.locked
        type.members[key] = value
      elsif owner.is_a?(Instance)
        return write(Reference.new(owner.payload, key, '...', reference.types), value, ctx)
      elsif owner.is_a?(Array)
        fail('TypeError', 'Element type declarations require a constrained container') if reference.types && !reference.types.empty?
        validate_write(owner, value)
        owner[index(owner, key)] = value
      elsif owner.is_a?(Hash)
        fail('TypeError', 'Element type declarations require a constrained container') if reference.types && !reference.types.empty?
        fail('TypeError', 'Object keys must be strings') unless key.is_a?(String)
        validate_write(owner, value)
        owner[Spoon.scalar_text(key)] = value
      else
        fail('TypeError', 'Value does not support element assignment')
      end
      value
    end

    def index(value, key)
      offset = integer(key)
      fail('IndexError', 'Index out of range') unless offset >= -value.length && offset < value.length
      offset
    end

    def member(value, key, mode = '', ctx = context)
      if TYPE_INFO.key?(key) && (value.is_a?(TypeValue) || mode == '.')
        return (value.is_a?(TypeValue) ? value : value_type(value)).public_send(TYPE_INFO[key])
      end
      return value.members[key] if value.is_a?(TypeValue) && mode != '.' && value.members.key?(key)
      type = value.respond_to?(:type_object) && value.type_object
      if type && (mode == '.' || mode == '...' && native_value(value))
        return type.members[key] if type.members.key?(key)
        fail('KeyError', "No member: #{key}")
      end
      actual_type = value_type(value)
      return actual_type.members[key] if mode == '.' && actual_type && actual_type.members.key?(key)
      return native_member(native_value(value), key, mode, ctx) if native_value(value)
      if ['', '..'].include?(mode) && type && type.members.key?('get_item')
        return call(type.members['get_item'], [value, key], {}, ctx)
      end
      return member(value.payload, key, mode == '.' ? '.' : '...', ctx) if value.is_a?(Instance)
      unless mode == '.'
        if value.is_a?(Hash)
          fail('TypeError', 'Object keys must be strings') unless key.is_a?(String)
          return value[key] if value.key?(key)
        elsif value.is_a?(Array) || value.is_a?(String) || value.is_a?(BinaryValue)
          fail('TypeError', 'Sequence indices must be integer numbers') unless kind(key) == 'number'
          offset = index(value, key)
          return value.is_a?(BinaryValue) ? BinaryValue.new(value.data.byteslice(offset, 1)) : value[offset]
        elsif value.is_a?(Namespace)
          scope = value.find(key)
          return scope.values[key] if scope
        end
        fail('TypeError', 'Value is not an indexable container') unless value.is_a?(Hash) || value.is_a?(Namespace) || value.is_a?(TypeValue)
        fail('KeyError', "No member: #{key}")
      end
      if value.respond_to?(:spoon_method)
        method = value.spoon_method(key, self, ctx)
        return method if method
      end
      fail('KeyError', "No member: #{key}")
    end

    def callable?(function, active = Set.new)
      type = function.respond_to?(:type_object) && function.type_object
      if type && !type.builtin && type.members.key?('call')
        return false if active.include?(function.object_id)
        active << function.object_id
        return callable?(type.members['call'], active)
      end
      function.is_a?(TypeValue) || function.is_a?(Function) || function.is_a?(PartialFactory) || function.is_a?(PartialFunction) || function.is_a?(BoundFunction) || function.respond_to?(:vm_call) || function.is_a?(Native) && function.value.respond_to?(:call)
    end

    def apply_arguments(arguments, ctx)
      values = arguments.map { |value| evaluate(value, ctx) }
      positional, keywords, seen_object = [], {}, false
      values.each do |value|
        if value.is_a?(Array)
          fail('TypeError', 'Array cannot follow object in apply') if seen_object
          positional.concat(value)
        elsif value.is_a?(Hash)
          seen_object = true
          keywords.update(value)
        else
          fail('TypeError', 'Apply requires array or object')
        end
      end
      [positional, keywords]
    end

    def resolve_type(value, ctx, allowed = [])
      return value if value.is_a?(TypeValue)
      if value.is_a?(String)
        return value if allowed.include?(value)
        owner = ctx.scope.find(value)
        resolved = owner ? owner.values[value] : types[value]
        return resolved if resolved.is_a?(TypeValue)
      end
      fail('TypeError', 'Expected a type name or type instance')
    end

    def type_values(value, ctx, allowed = [])
      values = value.is_a?(Array) ? value : [value]
      fail('TypeError', 'Empty type list') if values.empty?
      values.map { |item| resolve_type(item, ctx, allowed) }.uniq
    end

    def resolve_specs(specs, ctx, aliases: true, allowed: %w[any auto const frozen], memo: {})
      result = []
      specs.each do |spec|
        if memo.key?(spec.object_id)
          result.concat(memo[spec.object_id])
          next
        end
        first = result.length
        raw = spec[0].is_a?(Array) ? evaluate(spec[0], ctx) : spec[0]
        if raw.is_a?(Array)
          fail('TypeError', 'Type aliases are not allowed here') unless aliases
          fail('SyntaxError', 'Content types cannot follow a type alias') if spec.length > 1
          parser = Parser.new(raw.dup, types.keys)
          expanded = parser.types
          parser.finish
          fail('SyntaxError', 'Empty type alias') if expanded.empty?
          result.concat(resolve_specs(expanded, ctx, aliases: false, allowed: allowed, memo: memo))
        else
          target = resolve_type(raw, ctx, allowed)
          result << [target, *resolve_specs(spec.drop(1), ctx, aliases: false, memo: memo)]
        end
        memo[spec.object_id] = result.drop(first)
      end
      result
    end

    def prepare_types(specs, value, ctx)
      prepare_resolved(resolve_specs(specs || [], ctx), value, ctx)
    end

    def prepare_resolved(specs, value, ctx)
      resolved = specs.map { |spec| [spec[0] == 'auto' ? value_type(value) : spec[0], *spec.drop(1)] }
      changes = []
      return [resolved, changes] if resolved.empty?
      choices = resolved.reject { |spec| ['const', 'frozen'].include?(spec[0]) }
      unless choices.empty? || choices.any? { |spec| spec[0] == 'any' || spec[0].equal?(value_type(value)) }
        fail('TypeError', 'Type mismatch')
      end
      locked = resolved.any? { |spec| spec[0] == 'frozen' }
      fail('TypeError', 'frozen requires a container') if locked && !value.is_a?(ArrayValue) && !value.is_a?(ObjectValue)
      content = false
      choices.each do |spec|
        next if spec.length == 1 || spec[0] != 'any' && !spec[0].equal?(value_type(value))
        fail('TypeError', 'Content constraints require array or object') unless value.is_a?(ArrayValue) || value.is_a?(ObjectValue)
        content = true
        values = value.is_a?(Hash) ? value.values : value.to_a
        children = []
        spec.drop(1).each do |child|
          fail('TypeError', 'const is a variable constraint') if child[0] == 'const'
          if child[0] == 'auto'
            children.concat(values.map { |item| value_type(item) }.uniq.map { |type| [type, *child.drop(1)] })
          else
            children << child
          end
        end
        fail('TypeError', 'Cannot infer types from an empty container') if children.empty?
        names = children.map(&:first).reject { |item| item == 'frozen' }.uniq
        values.each { |item| changes.concat(prepare_resolved(children.reject { |child| child[0] == 'frozen' }, item, ctx)[1]) }
        constraint = names.empty? ? value.constraint : names.include?('any') ? nil : names
        if value.constraint && value.constraint != constraint
          fail('TypeError', 'Cannot change existing content constraints')
        end
        changes << [value, constraint, value.locked || locked || children.any? { |child| child[0] == 'frozen' }]
      end
      changes << [value, value.constraint, true] if locked && !content
      [resolved, changes]
    end

    def commit_constraints(changes)
      seen = {}
      changes.each do |container, names, locked|
        old = seen[container.object_id]
        fail('TypeError', 'Conflicting constraints on a shared container') if old && old != [names, locked]
        seen[container.object_id] = [names, locked]
      end
      changes.each { |container, names, locked| container.constraint, container.locked = names, locked }
    end

    def check_types(specs, value, ctx)
      _, changes = prepare_resolved(resolve_specs(specs, ctx, allowed: %w[any const frozen]), value, ctx)
      commit_constraints(changes)
    end

    def validate_write(container, value)
      fail('TypeError', 'Container is frozen') if container.respond_to?(:locked) && container.locked
      validate_content(container, value)
    end

    def validate_content(container, value)
      names = container.respond_to?(:constraint) && container.constraint
      return if !names || names.include?('any') || names.any? { |type| type.is_a?(String) ? kind(value) == type : value_type(value).equal?(type) }
      fail('TypeError', 'Container content type mismatch')
    end

    def argument_values(parameters, arguments, keywords, ctx)
      remaining, position, result = keywords.dup, 0, {}
      parameters.each do |parameter|
        name = parameter.name
        if parameter.option == '*'
          value, position = ArrayValue.new(arguments.drop(position)), arguments.length
        elsif parameter.option == '**'
          value, remaining = ObjectValue.new(remaining), {}
        elsif position < arguments.length
          fail('TypeError', 'Argument supplied twice: ' + name) if remaining.key?(name)
          value = arguments[position]
          position += 1
        elsif remaining.key?(name)
          value = remaining.delete(name)
        elsif parameter.has_default
          value = evaluate(parameter.default, ctx)
        else
          fail('TypeError', 'Missing argument: ' + name)
        end
        result[name] = value
      end
      fail('TypeError', 'Unexpected arguments') if position < arguments.length || !remaining.empty?
      result
    end

    def function_type_error(subject, specs, value, error)
      raise error unless error.name == 'TypeError'
      expected = specs.map { |spec| describe_type_spec(spec) }.join(' | ')
      fail('TypeError', "#{subject}: expected #{expected}, got :#{kind(value)}")
    end

    def describe_type_spec(spec)
      head = spec[0].is_a?(String) ? spec[0] : spec[0].is_a?(TypeValue) ? spec[0].name : '<type>'
      suffix = spec.length > 1 ? ' [' + spec.drop(1).map { |child| describe_type_spec(child) }.join(' | ') + ']' : ''
      ':' + head + suffix
    end

    def bind_values(parameters, values, ctx, extra_types = {})
      fail('TypeError', 'Namespace is frozen') if ctx.scope.locked
      assignments, changes = [], []
      parameters.each do |parameter|
        old = ctx.scope.constraints.fetch(parameter.name, [])
        exists = ctx.scope.values.key?(parameter.name)
        fail('TypeError', 'Cannot assign const') if exists && old.any? { |spec| spec[0] == 'const' }
        declarations = parameter.types.empty? ? old : parameter.types
        begin
          specs, pending = prepare_types(declarations, values[parameter.name], ctx)
          if !parameter.types.empty? && exists && old != specs.map { |spec| [spec[0]] }
            fail('TypeError', 'Cannot change an existing constraint')
          end
        rescue SpoonError => error
          function_type_error("Argument '#{parameter.name}'", declarations, values[parameter.name], error)
        end
        assignments << [parameter.name, specs.map { |spec| [spec[0]] }, values[parameter.name]]
        changes.concat(pending)
        if extra_types[parameter.name] && !extra_types[parameter.name].empty?
          begin
            changes.concat(prepare_types(extra_types[parameter.name], values[parameter.name], ctx)[1])
          rescue SpoonError => error
            function_type_error("Argument '#{parameter.name}'", extra_types[parameter.name], values[parameter.name], error)
          end
        end
      end
      commit_constraints(changes)
      assignments.each { |name, specs, value| ctx.scope.constraints[name], ctx.scope.values[name] = specs, value }
    end

    def bind_arguments(parameters, arguments, keywords, ctx, extra_types = {})
      values = argument_values(parameters, arguments, keywords, ctx)
      bind_values(parameters, values, ctx, extra_types)
      values
    end

    def expand(parameters, value, ctx)
      args, kwargs = value.is_a?(Array) ? [value.to_a, {}] : value.is_a?(Hash) ? [[], value.dup] : [nil, nil]
      fail('TypeError', 'Expansion requires array or object') unless args
      bind_values(parameters, argument_values(parameters, args, kwargs, ctx), ctx)
    end

    def call(function, arguments, keywords, ctx)
      fail('TypeError', 'Expected a callable value') unless callable?(function)
      type = function.respond_to?(:type_object) && function.type_object
      if type && !type.builtin && type.members.key?('call')
        return call(type.members['call'], [function, *arguments], keywords, ctx)
      end
      return call(function.target, [function.receiver, *arguments], keywords, ctx) if function.is_a?(BoundFunction)
      return function.vm_call(self, arguments, keywords, ctx) if function.respond_to?(:vm_call)
      if function.is_a?(Native)
        begin
          result = function.value.call(*arguments.map { |value| outgoing(value, ctx) }, **keywords.to_h { |key, value| [key.to_sym, outgoing(value, ctx)] })
          return incoming(result)
        rescue StandardError => error
          raise error if error.is_a?(SpoonError)
          fail('NativeError', Native.new(error))
        end
      end
      underlying = function
      underlying = underlying.target while underlying.is_a?(PartialFactory) || underlying.is_a?(PartialFunction)
      if underlying.is_a?(Function) && underlying.interpreter && !underlying.interpreter.equal?(self)
        return underlying.interpreter.call(function, arguments, keywords, ctx)
      end
      return construct_type(function, arguments, keywords, ctx) if function.is_a?(TypeValue)
      if function.is_a?(PartialFactory)
        local = ctx.with(scope: Namespace.new(function.closure))
        extra = function.target.parameters.to_h { |parameter| [parameter.name, parameter.types] }
        fixed = bind_arguments(function.parameters, arguments, keywords, local, extra).dup
        return PartialFunction.new(function.target, fixed)
      end
      if function.is_a?(PartialFunction)
        fail('TypeError', 'Cannot override a fixed argument') unless (keywords.keys & function.fixed.keys).empty?
        named, position, variadic = keywords.dup, 0, []
        function.parameters.each do |parameter|
          if parameter.option == '*'
            variadic, position = arguments.drop(position), arguments.length
            break
          end
          break if parameter.option == '**' || position == arguments.length
          fail('TypeError', 'Argument supplied twice: ' + parameter.name) if named.key?(parameter.name)
          named[parameter.name] = arguments[position]
          position += 1
        end
        fail('TypeError', 'Unexpected positional arguments') if position < arguments.length
        named.update(function.fixed)
        return variadic.empty? ? call(function.target, [], named, ctx) : call_with_varargs(function.target, named, variadic, ctx)
      end
      if function.is_a?(Function)
        local = Context.new(scope: Namespace.new(function.closure), previous: ctx.previous, in_function: true,
                            loop_depth: 0, document: function.document, compiled: function.compiled)
        bind_arguments(function.parameters, arguments, keywords, local)
        return execute_function(function, local)
      end
      fail('TypeError', 'Value is not callable')
    end

    def call_with_varargs(function, named, variadic, ctx)
      if function.is_a?(BoundFunction)
        first = function.target.parameters&.first
        fail('TypeError', 'Unexpected positional receiver') unless first && first.option != '**'
        return call_with_varargs(function.target, named, [function.receiver, *variadic], ctx) if first.option == '*'
        fail('TypeError', 'Argument supplied twice: ' + first.name) if named.key?(first.name)
        return call_with_varargs(function.target, named.merge(first.name => function.receiver), variadic, ctx)
      end
      if function.is_a?(PartialFunction)
        fail('TypeError', 'Cannot override a fixed argument') unless (named.keys & function.fixed.keys).empty?
        return call_with_varargs(function.target, named.merge(function.fixed), variadic, ctx)
      end
      fail('TypeError', 'Variadic forwarding requires a function') unless function.is_a?(Function)
      local = Context.new(scope: Namespace.new(function.closure), previous: ctx.previous, in_function: true,
                          loop_depth: 0, document: function.document, compiled: function.compiled)
      remaining = named.dup
      function.parameters.each do |parameter|
        if parameter.option == '*'
          value = ArrayValue.new(variadic)
        elsif parameter.option == '**'
          value, remaining = ObjectValue.new(remaining), {}
        elsif remaining.key?(parameter.name)
          value = remaining.delete(parameter.name)
        elsif parameter.has_default
          value = evaluate(parameter.default, local)
        else
          fail('TypeError', 'Missing argument: ' + parameter.name)
        end
        write(Reference.new(local.scope, parameter.name, 'variable', parameter.types), value, local)
      end
      fail('TypeError', 'Unexpected arguments') unless remaining.empty?
      execute_function(function, local)
    end

    def execute_function(function, local)
      begin
        result = sequence(function.definition[:code], local)
      rescue ReturnSignal => signal
        result = signal.value
      end
      begin
        check_types(function.definition[:return_types], result, local)
      rescue SpoonError => error
        function_type_error('Return value', function.definition[:return_types], result, error)
      end
      result
    end

    def compile_function(function)
      fail('TypeError', 'compile requires a Spoon function') unless function.is_a?(Function)
      return function if function.compiled
      copy = function.dup
      copy.definition = Spoon.ast(:definition, **function.definition.fields.merge(code: Spoon.literal(function.definition[:code])))
      copy.compiled = {}
      copy.definition[:code].each do |command|
        if command.is_a?(Array) && command[0].is_a?(String) && !syntax.include?(command[0])
          copy.compiled[[command.object_id, types.keys]] = [command, Parser.new(command, types.keys).command]
        end
      end
      copy
    end

    def protocol_member(value, key, ctx)
      return member(value, key, '...', ctx) if native_value(value)
      return value[key] if value.is_a?(Hash) && value.key?(key)
      return value.find(key).values[key] if value.is_a?(Namespace) && value.find(key)
      member(value, key, '.', ctx)
    end

    def iterate(value, ctx)
      iterator = call(protocol_member(value, 'to_iterator', ctx), [value], {}, ctx)
      Enumerator.new do |output|
        loop do
          begin
            item = call(member(iterator, 'next', '.', ctx), [iterator], {}, ctx)
          rescue SpoonError => error
            raise unless error.name == 'StopIteration'
            break
          end
          output << item
        end
      end
    end

    def is_reiterable(value, ctx)
      begin
        method = protocol_member(value, 'is_reiterable', ctx)
      rescue SpoonError => error
        raise unless error.name == 'KeyError'
        return false
      end
      boolean(call(method, [value], {}, ctx))
    end

    def loop_values(value, mode, target, code, ctx, operator)
      results, last = ArrayValue.new, nil
      iterate(value, ctx).each_with_index do |item, index|
        host.check_cancelled
        local = ctx.with(previous: index, loop_depth: ctx.loop_depth + 1)
        mode == '=>' ? write(reference(target, local, assignment: true), item, local) : expand(target, item, local)
        begin
          result = sequence(code, local)
        rescue ContinueSignal
          next
        rescue BreakSignal => signal
          return operator == 'each' ? signal.value : results
        end
        results << (operator == 'filter' ? item : result) if operator == 'map' || operator == 'filter' && boolean(result)
        last = result
      end
      operator == 'each' ? last : results
    end

    def syntax_call(name, arguments, ctx)
      if %w[if while].include?(name) && arguments[0].is_a?(Immediate)
        arguments = [[arguments[0]], *arguments.drop(1)]
      end
      case name
      when 'spoon', 'run', 'eval', 'exec'
        local = name == 'eval' || name == 'exec' ? ctx.with(scope: Namespace.new(ctx.scope)) : ctx.with
        if name == 'exec'
          arguments.each { |value| local.previous = json_evaluate(value, local) }
          local.previous
        else
          sequence(arguments, local)
        end
      when ''
        ArrayValue.new(arguments.map { |value| evaluate(value, ctx) })
      when '//'
        ctx.previous
      when '!!'
        fail('SyntaxError', '!! expects a command and a handler') if arguments.length < 2
        command = arguments[0]
        fail('SyntaxError', '!! expects a command array') unless command.is_a?(Array) && command[0].is_a?(String)
        begin
          evaluate(command, ctx)
        rescue SpoonError => error
          handle(error, arguments.drop(1), ctx)
        end
      when 'throw'
        fail('TypeError', 'throw requires an error name') if arguments.empty?
        values = arguments.map { |value| evaluate(value, ctx) }
        fail('TypeError', 'Error name must be string') unless values[0].is_a?(String)
        raise SpoonError.new(*values)
      when 'compile'
        fail('TypeError', 'compile expects one function') unless arguments.length == 1
        compile_function(evaluate(arguments[0], ctx))
      when 'print', 'printf', 'sprintf'
        previous = ctx.previous
        if name == 'print'
          values = arguments.empty? ? [previous] : arguments.map { |value| evaluate(value, ctx) }
          text = values.map { |value| Spoon.display(value) }.join(' ')
        else
          text = Spoon.formatted(*arguments.map { |value| evaluate(value, ctx) })
          return text if name == 'sprintf'
        end
        @stdout.write(text + "\n")
        previous
      when 'format', '%%'
        fail('TypeError', 'Expected template string') if arguments.empty?
        values = arguments.map { |value| evaluate(value, ctx) }
        fail('TypeError', 'Template must be string') unless values[0].is_a?(String)
        if name == '%%'
          template = call(evaluate(['gettext'], ctx), [values[0]], {}, ctx)
          fail('TypeError', 'gettext must return string') unless template.is_a?(String)
          return Spoon.formatted(template, *values.drop(1))
        end
        local = ctx.with(scope: Namespace.new(ctx.scope))
        values.drop(1).each_with_index { |value, index| local.scope.values['$' + (index + 1).to_s] = value }
        format_template(values[0], local)
      when 'return', 'break', 'continue'
        fail('SyntaxError', 'return outside a function') if name == 'return' && !ctx.in_function
        fail('SyntaxError', name + ' outside a loop') if name != 'return' && ctx.loop_depth.to_i.zero?
        value = arguments.empty? ? ctx.previous : expression(arguments, ctx)
        raise({'return' => ReturnSignal, 'break' => BreakSignal, 'continue' => ContinueSignal}.fetch(name).new(value))
      when 'if'
        node(Spoon.parse_branches(arguments), ctx)
      when 'for', 'while', 'try'
        control(name, arguments, ctx)
      when 'input', 'confirm', 'alert'
        fail('TypeError', name + ' expects one message') unless arguments.length == 1
        message = evaluate(arguments[0], ctx)
        fail('TypeError', 'Message must be string') unless message.is_a?(String)
        return boolean(@confirm.call(message)) if name == 'confirm'
        if name == 'alert'
          @alert.call(message)
          return message
        end
        answer = @prompt.call(message)
        fail('EOFError', 'End of input') if answer.nil?
        fail('TypeError', 'Prompt must return string or nil') unless answer.is_a?(String)
        Spoon.scalar_text(answer)
      when 'environ', 'require', 'file_read', 'file_write', 'file_request', 'file_open', 'file_close'
        host.syntax(self, name, arguments, ctx)
      when 'import'
        fail('TypeError', 'import expects a module path') if arguments.empty?
        declarations = Spoon.import_bindings(arguments.drop(1))
        namespace = host.import_module(self, evaluate(arguments[0], ctx), ctx)
        assignments = declarations.map do |source, destination|
          key = source || '$default'
          if key == '*'
            [destination, namespace]
          else
            if !namespace.values.key?(key) || namespace.builtin_values&.key?(key) && namespace.values[key].equal?(namespace.builtin_values[key])
              fail('KeyError', 'No module export: ' + key)
            end
            [destination, namespace.values[key]]
          end
        end
        assignments.each { |destination, value| write(reference(Spoon.parse_target(destination), ctx, assignment: true), value, ctx) }
        namespace
      when 'native_import', 'native_eval', 'native_callback'
        native_syntax(name, arguments, ctx)
      when 'json_parse', 'json_stringify', 'json_serialize'
        fail('TypeError', 'Expected value and options') unless (1..2).cover?(arguments.length)
        values = arguments.map { |value| evaluate(value, ctx) }
        options = values[1] || {}
        fail('TypeError', 'JSON options must be an object') unless options.is_a?(Hash)
        if name == 'json_parse'
          fail('TypeError', 'json_parse expects string') unless values[0].is_a?(String)
          return json_evaluate(Spoon.loads(values[0]), ctx)
        end
        serialize = name == 'json_serialize'
        code = call(member(values[0], 'to_json_code', '.', ctx), [values[0], serialize], {}, ctx)
        validate_code(code)
        Spoon.dumps(serialize ? ['spoon', code] : code, **options.transform_keys(&:to_sym))
      when 'type'
        arguments.length == 1 ? value_type(evaluate(arguments[0], ctx)) : define_type(arguments, ctx)
      when 'pos', 'neg', 'not', 'inv', 'int', 'abs', 'callable'
        value = arguments.empty? ? ctx.previous : expression(arguments, ctx)
        return callable?(value) if name == 'callable'
        raw = value.is_a?(Instance) ? value.payload : value
        return !boolean(raw) if name == 'not'
        fail('TypeError', name + ' requires number') unless kind(raw) == 'number'
        case name
        when 'pos' then +raw
        when 'neg' then -raw
        when 'inv' then ~integer(raw)
        when 'int' then Spoon.truncate_number(raw)
        when 'abs' then raw.abs
        end
      when 'range', 'zip', 'product', 'deepcopy', 'delete'
        utility(name, arguments, ctx)
      when 'binder', 'bind', 'bind_apply'
        bind_syntax(name, arguments, ctx)
      when 'unbind_receiver'
        fail('TypeError', 'unbind_receiver expects one function') unless arguments.length == 1
        unbind_receiver(evaluate(arguments[0], ctx))
      else
        owner = ctx.scope.find(name)
        if owner && owner.values[name].respond_to?(:syntax?) && owner.values[name].syntax?
          return owner.values[name].vm_call(self, arguments, {}, ctx)
        end
        fail('NameError', 'Unknown syntax function: ' + name)
      end
    end

    def handle(error, handler, ctx)
      raw = handler[0]
      if raw.is_a?(Hash)
        fail('SyntaxError', 'An error map must be the only handler') unless handler.length == 1
        fail('SyntaxError', 'Null exception handlers are unsupported') if raw.values.any?(&:nil?)
        raise error unless raw.key?(error.name)
        raw = raw[error.name]
        handler = [raw]
      end
      local = ctx.with(error: error, previous: ArrayValue.new(error.value))
      raise SpoonError.new(raw, *handler.drop(1).map { |value| evaluate(value, local) }) if raw.is_a?(String)
      fail('SyntaxError', 'Expected error name or command handler') unless handler.length == 1 && raw.is_a?(Array) && raw[0].is_a?(String)
      evaluate(raw, local)
    end

    def control(name, arguments, ctx)
      if name == 'for'
        unless arguments.length == 4 && ['=>', '=>>'].include?(arguments[1]) && arguments[3].is_a?(Array)
          fail('SyntaxError', 'for expects iterable, binding, target and code')
        end
        value = evaluate(arguments[0], ctx)
        target = arguments[1] == '=>' ? Spoon.parse_target(arguments[2], types.keys) : Spoon.parse_parameters(arguments[2], types.keys)
        last = nil
        iterate(value, ctx).each_with_index do |item, index|
          local = ctx.with(previous: index, loop_depth: ctx.loop_depth + 1)
          arguments[1] == '=>' ? write(reference(target, local, assignment: true), item, local) : expand(target, item, local)
          begin
            last = sequence(arguments[3], local)
          rescue ContinueSignal
            next
          rescue BreakSignal => signal
            return signal.value
          end
        end
        return last
      end
      if name == 'while'
        fail('SyntaxError', 'while expects condition and code') unless arguments.length == 2 && arguments[1].is_a?(Array)
        local, index = ctx.with(loop_depth: ctx.loop_depth + 1), 0
        loop do
          raw = arguments[0]
          result = raw.is_a?(Array) && !raw[0].is_a?(String) ? expression(raw, local) : evaluate(raw, local)
          break unless boolean(result)
          local.previous = index
          index += 1
          begin
            sequence(arguments[1], local)
          rescue ContinueSignal => signal
            local.previous = signal.value
          rescue BreakSignal => signal
            return signal.value
          end
          host.check_cancelled
        end
        return local.previous
      end
      fail('SyntaxError', 'try expects code and catch/finally') unless [3, 5].include?(arguments.length) && arguments[0].is_a?(Array)
      clauses = {}
      arguments.drop(1).each_slice(2) do |key, code|
        unless ['catch', 'finally'].include?(key) && !clauses.key?(key) && !clauses.key?('finally') && code.is_a?(Array)
          fail('SyntaxError', 'Invalid try clauses')
        end
        clauses[key] = code
      end
      local = ctx.with
      begin
        begin
          sequence(arguments[0], local)
        rescue SpoonError => error
          raise unless clauses.key?('catch')
          sequence(clauses['catch'], local.with(error: error, previous: Spoon.literal(error.value)))
        end
      ensure
        host.cleanup { sequence(clauses['finally'], local) } if clauses.key?('finally')
      end
    end

    def bind_syntax(name, arguments, ctx)
      fail('TypeError', name + ' expects a function') if arguments.empty?
      target = evaluate(arguments[0], ctx)
      if name == 'bind' && arguments.length == 2 && target.respond_to?(:vm_call)
        return BoundFunction.new(target, evaluate(arguments[1], ctx))
      end
      unless [Function, PartialFactory, PartialFunction, BoundFunction].any? { |type| target.is_a?(type) } && target.parameters
        fail('TypeError', name + ' requires a Spoon function with named parameters')
      end
      if name == 'binder'
        parameters = Spoon.parse_parameters(arguments.drop(1), types.keys)
        available = target.parameters.to_h { |parameter| [parameter.name, parameter] }
        parameters.each do |parameter|
          if parameter.option || !available.key?(parameter.name) || available[parameter.name].option
            fail('TypeError', 'Unknown or variadic partial parameter: ' + parameter.name)
          end
          parameter.default = Immediate.new(evaluate(parameter.default, ctx)) if parameter.has_default
        end
        return PartialFactory.new(target, parameters, ctx.scope)
      end
      positional, named = name == 'bind_apply' ? apply_arguments(arguments.drop(1), ctx) : [arguments.drop(1).map { |value| evaluate(value, ctx) }, {}]
      available = target.parameters.reject(&:option)
      fail('TypeError', 'Cannot fix a variadic or unexpected argument') if positional.length > available.length
      fixed = available.zip(positional).first(positional.length).to_h { |parameter, value| [parameter.name, value] }
      named.each do |key, value|
        fail('TypeError', 'Argument supplied twice: ' + key) if fixed.key?(key)
        fail('TypeError', 'Unknown or already fixed argument: ' + key) unless available.any? { |parameter| parameter.name == key }
        fixed[key] = value
      end
      parameters = available.select { |parameter| fixed.key?(parameter.name) }.map { |parameter| parameter.dup.tap { |copy| copy.has_default = false } }
      bind_values(parameters, fixed, ctx.with(scope: Namespace.new(ctx.scope)))
      PartialFunction.new(target, fixed)
    end

    def unbind_receiver(function)
      return unbind_receiver(function.target) if function.is_a?(BoundFunction)
      if function.is_a?(PartialFunction)
        target = unbind_receiver(function.target)
        return target.equal?(function.target) ? function : PartialFunction.new(target, function.fixed.dup)
      end
      if function.is_a?(PartialFactory)
        target = unbind_receiver(function.target)
        return target.equal?(function.target) ? function : PartialFactory.new(target, function.parameters, function.closure)
      end
      fail('TypeError', 'unbind_receiver requires a Spoon function') unless function.is_a?(Function)
      function
    end

    def utility(name, arguments, ctx)
      if name == 'delete'
        fail('TypeError', 'delete expects one reference') unless arguments.length == 1
        target = Spoon.parse_target(arguments[0])
        scoped = %w[local outer global].include?(target[:root][:value])
        fail('SyntaxError', 'delete only accepts a variable') unless target[:steps].length == (scoped ? 1 : 0) && target[:types].empty?
        reference = reference(target, ctx, assignment: true)
        owner, key = reference.owner, reference.key
        fail('TypeError', 'Cannot delete const') if owner.locked || owner.constraints.fetch(key, []).any? { |spec| spec[0] == 'const' }
        fail('NameError', 'Undefined variable: ' + key) unless owner.values.key?(key)
        existing = owner.values[key]
        if existing.is_a?(TypeValue) && owner.equal?(owner.global_scope) && existing.name == key
          fail('TypeError', 'Built-in type names are read-only') if existing.builtin
          types.delete(key) if types[key].equal?(existing)
        end
        owner.values.delete(key)
        owner.constraints.delete(key)
        return ctx.previous
      end
      values = arguments.map { |value| evaluate(value, ctx) }
      case name
      when 'range'
        fail('TypeError', 'range expects 1 to 3 integers') unless (1..3).cover?(values.length)
        numbers = values.map { |value| integer(value) }
        start, stop, step = numbers.length == 1 ? [0, numbers[0], 1] : [numbers[0], numbers[1], numbers[2] || 1]
        fail('ValueError', 'range step must not be zero') if step.zero?
        factory = -> do
          Enumerator.new do |output|
            current = start
            while step.positive? ? current < stop : current > stop
              output << current
              current += step
            end
          end
        end
        IteratorValue.new(factory.call, factory)
      when 'zip'
        result = ArrayValue.new
        return result if values.empty?
        iterators = values.map { |value| iterate(value, ctx) }
        loop do
          begin
            row = iterators.map(&:next)
          rescue StopIteration
            break
          end
          result << ArrayValue.new(row)
        end
        result
      when 'product'
        fail('TypeError', 'Inner product inputs must be reiterable') if values.drop(1).any? { |value| !is_reiterable(value, ctx) }
        iterator = Enumerator.new do |output|
          walk = lambda do |depth, prefix|
            if depth == values.length
              output << ArrayValue.new(prefix)
            else
              iterate(values[depth], ctx).each { |item| walk.call(depth + 1, [*prefix, item]) }
            end
          end
          walk.call(0, [])
        end
        IteratorValue.new(iterator)
      when 'deepcopy'
        fail('TypeError', 'deepcopy expects value and optional callback') unless (1..2).cover?(values.length)
        memo = {}
        clone = lambda do |value; result, type, reference|
          reference = !%w[null boolean number string].include?(kind(value))
          return memo[value.object_id] if reference && memo.key?(value.object_id)
          type = types[kind(value)]
          result = if values.length == 2
                     call(values[1], [value], {}, ctx)
                   elsif type && type.members.key?('copy')
                     call(type.members['copy'], [value], {}, ctx)
                   else
                     value
                   end
          memo[value.object_id] = result if reference
          unless result.equal?(value)
            if result.is_a?(Array)
              replacement = value.map { |item| clone.call(item) }
              replacement.each { |item| validate_content(result, item) }
              result.replace(replacement)
            elsif result.is_a?(Hash)
              replacement = value.to_h { |key, item| [key, clone.call(item)] }
              replacement.each_value { |item| validate_content(result, item) }
              result.clear
              result.update(replacement)
            end
          end
          result
        end
        clone.call(values[0])
      end
    end
  end
end

module Spoon
  def self.native_display(value)
    text = value.to_s
    text.is_a?(String) ? text : '<native>'
  rescue StandardError
    '<native>'
  end

  def self.display(value)
    return display(value.payload) if value.is_a?(Instance)
    return value if value.is_a?(String)
    return '<' + byte_encode(value.data) + '>' if value.is_a?(BinaryValue)
    return '`' + native_display(value.value) + '`' if value.is_a?(Native)
    return function_display(value) if kind(value) == 'function'
    encode = lambda do |item, active|
      case item.is_a?(Array) ? 'array' : item.is_a?(Hash) ? 'object' : kind(item)
      when 'null' then 'null'
      when 'boolean' then item ? 'true' : 'false'
      when 'number'
        if item.is_a?(Float) && !item.finite?
          item.nan? ? 'NaN' : item.positive? ? 'Infinity' : '-Infinity'
        else
          item.is_a?(Float) && item == item.to_i ? item.to_i.to_s : item.to_s
        end
      when 'string' then JSON.generate(item)
      when 'array', 'object'
        fail('ValueError', 'Circular value') if active.include?(item.object_id)
        active.add(item.object_id)
        begin
          item.is_a?(Array) ? '[' + item.map { |child| encode.call(child, active) }.join(',') + ']' : '{' + item.map { |key, child| JSON.generate(key) + ':' + encode.call(child, active) }.join(',') + '}'
        ensure
          active.delete(item.object_id)
        end
      when 'type' then '["type",' + JSON.generate(item.name) + ']'
      when 'binary' then JSON.generate('<' + byte_encode(item.data) + '>')
      else JSON.generate(kind(item) == 'function' ? function_display(item) : '<' + kind(item) + '>')
      end
    end
    if value.respond_to?(:constraint) && value.constraint && (value.is_a?(Array) || value.is_a?(Hash))
      value = [kind(value), value, value.constraint.map { |type| ':' + (type.is_a?(String) ? type : type.name) }]
    end
    encode.call(value, Set.new)
  end

  def self.function_display(value)
    fixed, receivers, factory = {}, {}, nil
    current = value
    while current.respond_to?(:target)
      if current.is_a?(BoundFunction)
        parameters = current.target.respond_to?(:parameters) && current.target.parameters
        receivers[parameters[0].name] = current.receiver if parameters && !parameters.empty?
      end
      fixed.merge!(current.fixed) if current.is_a?(PartialFunction)
      factory = current.parameters if current.is_a?(PartialFactory)
      current = current.target
    end
    return '<function>' unless current.is_a?(Function)
    type_text = ->(specs) { specs.map { |spec| ' :' + spec.map { |part| part.is_a?(TypeValue) ? part.name : part.to_s }.join('.') }.join }
    short = lambda do |item|
      text = if %w[array object].include?(kind(item))
               '<' + kind(item) + ' ...>'
             elsif %w[null boolean number string].include?(kind(item))
               item.is_a?(String) ? JSON.generate(item) : display(item)
             else
               '<' + kind(item) + '>'
             end
      text.length > 12 ? text[0, 9] + '...' : text
    end
    parameters = current.parameters.map do |parameter|
      text = parameter.option.to_s + parameter.name + type_text.call(parameter.types)
      if receivers.key?(parameter.name)
        text += '=' + short.call(receivers[parameter.name]) + ' [receiver]'
      elsif fixed.key?(parameter.name)
        text += '=' + short.call(fixed[parameter.name]) + ' [fixed]'
      elsif parameter.has_default
        text += '=' + short.call(parameter.default.is_a?(Immediate) ? parameter.default.value : parameter.default)
      end
      text
    end
    label = current.compiled ? 'function compiled' : 'function'
    label += ' binder(' + factory.map(&:name).join(', ') + ')' if factory
    '<' + label + ' (' + parameters.join(', ') + ')' + type_text.call(current.definition[:return_types]) + '>'
  end

  def self.matches(left, right)
    return false unless kind(left) == kind(right)
    return left.length == right.length && left.each_index.all? { |index| matches(left[index], right[index]) } if left.is_a?(Array)
    return left.keys.to_set == right.keys.to_set && left.all? { |key, value| matches(value, right[key]) } if left.is_a?(Hash)
    equal(left, right)
  end

  class Interpreter
    def builtin_method(type_name, name, arguments, ctx)
      receiver, *options = arguments
      value = receiver.is_a?(Instance) ? receiver.payload : receiver
      return native_builtin_method(name, value, options, ctx) if type_name == 'native' && !%w[to_json_code].include?(name)
      if type_name == 'stream' && !%w[to_string to_json_code to_array].include?(name)
        return IteratorValue.new(Enumerator.new { |output| loop { line = value.invoke('read_line'); break if line.empty?; output << line } }) if name == 'to_iterator'
        return value.invoke(name, *options)
      end
      case name
      when 'to_string' then return scalar(value, 'string', *options)
      when 'to_number' then return scalar(value, 'number', *options)
      when 'to_binary' then return binary_construct(value, *options)
      when 'to_json_code' then return json_code(receiver, boolean(options[0]), ctx)
      when 'copy'
        return value if %w[null boolean number string binary type].include?(kind(value))
        return value.dup
      when 'length' then return value.is_a?(Namespace) ? value.values.length : value.length
      when 'is_empty' then return value.empty?
      when 'is_reiterable'
        return !value.factory.nil? if value.is_a?(IteratorValue)
        return !value.key?('to_iterator') if value.is_a?(Hash)
        return value.find('to_iterator').nil? if value.is_a?(Namespace)
        return true
      when 'to_array' then return ArrayValue.new(iterate(value, ctx).to_a)
      when 'to_object'
        return ObjectValue.new(value.values) if value.is_a?(Namespace)
        return object_update(ObjectValue.new, value, ctx)
      when 'to_iterator'
        return value.factory ? IteratorValue.new(value.factory.call) : value if value.is_a?(IteratorValue)
        entries = if value.is_a?(Hash) || value.is_a?(Namespace)
                    (value.is_a?(Namespace) ? value.values : value).map { |key, child| ArrayValue.new([key, child]) }
                  elsif value.is_a?(String)
                    value.each_char
                  elsif value.is_a?(BinaryValue)
                    value.data.each_byte.map { |byte| BinaryValue.new(byte.chr) }
                  else
                    value
                  end
        return IteratorValue.new(entries.each)
      when 'next' then return value.next
      when 'set_type'
        if value.is_a?(TypeValue)
          fail('TypeError', 'Only user types can be made const') unless options == ['frozen'] && value.base
          value.locked = true
          value.members.locked = true if value.members.respond_to?(:locked=)
          return value
        end
        return namespace_constraints(value, options[0], ctx) if value.is_a?(Namespace) && options.length == 1
        return container_constraints(value, options.length == 1 ? options[0] : options, ctx)
      end
      case type_name
      when 'array' then array_method(value, name, options, ctx)
      when 'object' then object_method(value, name, options, ctx)
      when 'string', 'binary' then sequence_method(value, name, options, ctx)
      when 'number'
        return Spoon.truncate_number(value) if name == 'int'
        return value.abs if name == 'abs'
        return round_number(value, *options) if name == 'round'
        fail('KeyError', 'No member: ' + name)
      else
        fail('KeyError', 'No member: ' + name)
      end
    end

    def commit_container(value, replacement)
      fail('TypeError', 'Container is frozen') if value.locked
      (replacement.is_a?(Hash) ? replacement.values : replacement).each { |item| validate_write(value, item) }
      value.replace(replacement)
      value
    end

    def object_update(value, other, ctx)
      incoming = iterate(other, ctx).each_with_object({}) do |pair, result|
        pair = [pair, nil] if pair.is_a?(String)
        fail('TypeError', 'Expected keys or [string key, value] pairs') unless pair.is_a?(Array) && pair.length == 2 && pair[0].is_a?(String)
        result[pair[0]] = pair[1]
      end
      commit_container(value, value.merge(incoming))
    end

    def object_method(value, name, options, ctx)
      key = options[0]
      if %w[get has_key set_default remove delete].include?(name)
        fail('TypeError', 'Object key must be string') unless key.is_a?(String)
        case name
        when 'get' then return value.fetch(key, options[1])
        when 'has_key' then return value.key?(key)
        when 'set_default'
          return value[key] if value.key?(key)
          validate_write(value, options[1])
          return value[key] = options[1]
        when 'remove', 'delete'
          fail('TypeError', 'Container is frozen') if value.locked
          return value.delete(key) { name == 'remove' || options.length == 2 ? options[1] : fail('KeyError', key) } if name == 'remove' || options.length == 2
          fail('KeyError', key) unless value.key?(key)
          value.delete(key)
          return value
        end
      end
      return ArrayValue.new(value.keys) if name == 'keys'
      return ArrayValue.new(value.values) if name == 'values'
      return ArrayValue.new(value.map { |item| ArrayValue.new(item) }) if name == 'items'
      return commit_container(value, {}) if name == 'clear'
      return object_update(value, options[0], ctx) if name == 'update'
      other = options[0]
      if %w[keys_equal is_subset is_superset is_disjoint].include?(name)
        fail('TypeError', 'Expected object') unless other.is_a?(Hash)
        left, right = value.keys.to_set, other.keys.to_set
        return {'keys_equal' => -> { left == right }, 'is_subset' => -> { left.subset?(right) }, 'is_superset' => -> { left.superset?(right) }, 'is_disjoint' => -> { left.disjoint?(right) }}.fetch(name).call
      end
      operation = name.delete_suffix('_update')
      if %w[union intersection difference symmetric_difference].include?(operation)
        fail('TypeError', 'symmetric_difference expects one object') if operation == 'symmetric_difference' && options.length != 1
        result = ObjectValue.new(value)
        options.each do |item|
          fail('TypeError', 'Expected object') unless item.is_a?(Hash)
          keys = case operation
                 when 'union' then result.keys | item.keys
                 when 'intersection' then result.keys & item.keys
                 when 'difference' then result.keys - item.keys
                 when 'symmetric_difference' then (result.keys - item.keys) | (item.keys - result.keys)
                 end
          result = ObjectValue.new(keys.to_h { |entry| [entry, result.key?(entry) ? result[entry] : item[entry]] })
        end
        return name.end_with?('_update') ? commit_container(value, result) : result
      end
      fail('KeyError', 'No member: ' + name)
    end

    def array_method(value, name, options, ctx)
      case name
      when 'map', 'each', 'filter'
        fail('TypeError', 'Expected a function') unless callable?(options[0])
        output = ArrayValue.new
        result = nil
        value.each_with_index do |item, index|
          result = call(options[0], [item], {}, ctx.with(previous: index))
          output << (name == 'filter' ? item : result) if name != 'each' && (name != 'filter' || boolean(result))
        end
        return name == 'each' ? result : output
      when 'sort'
        compare = options.empty? ? ->(left, right) { Spoon.spaceship(left, right) } : ->(left, right) { call(options[0], [left, right], {}, ctx) }
        sorted = value.each_with_index.sort do |(left, first), (right, second)|
          result = compare.call(left, right)
          fail('TypeError', 'Comparator must return a non-NaN number') unless kind(result) == 'number' && !(result.is_a?(Float) && result.nan?)
          result == 0 ? first <=> second : result > 0 ? 1 : -1
        end
        return ArrayValue.new(sorted.map(&:first))
      when 'sum', 'min', 'max'
        fail('TypeError', 'Expected number elements') unless value.all? { |item| kind(item) == 'number' }
        fail('ValueError', 'Empty array') if value.empty? && name != 'sum'
        return value.public_send(name)
      when 'join'
        fail('TypeError', 'Separator must be string') unless options[0].is_a?(String)
        return value.map { |item| Spoon.display(item) }.join(options[0]).freeze
      when 'push', 'insert', 'extend'
        items = name == 'extend' ? options[0] : [options[0]]
        fail('TypeError', 'Expected array') unless items.is_a?(Array)
        offset = name == 'push' || name == 'extend' && options[1].nil? ? value.length : integer(options[1])
        offset += value.length if offset < 0
        fail('IndexError', 'Index out of range') unless (0..value.length).cover?(offset)
        result = value.dup
        result.insert(offset, *items)
        return commit_container(value, result)
      when 'pop', 'remove'
        fail('TypeError', 'Container is frozen') if value.locked
        offset = index(value, name == 'pop' ? -1 : options[0])
        return value.delete_at(offset)
      when 'delete'
        start, finish = slice_bounds(value.length, options[0], options[1], 1)
        result = value.dup
        result.slice!(start, [finish - start, 0].max)
        return commit_container(value, result)
      when 'clear' then return commit_container(value, [])
      end
      sequence_method(value, name, options, ctx)
    end

    def slice_bounds(length, start, finish, step)
      normalize = lambda do |offset, fallback|
        next fallback if offset.nil?
        offset = integer(offset)
        offset += length if offset < 0
        [[offset, step > 0 ? 0 : -1].max, step > 0 ? length : length - 1].min
      end
      [normalize.call(start, step > 0 ? 0 : length - 1), normalize.call(finish, step > 0 ? length : -1)]
    end

    def sequence_method(value, name, options, ctx)
      binary = value.is_a?(BinaryValue)
      raw = binary ? value.data : value
      wrap = ->(item) { binary ? BinaryValue.new(item) : value.is_a?(Array) ? ArrayValue.new(item) : item.freeze }
      case name
      when 'get'
        offset = integer(options[0]); offset += raw.length if offset < 0
        return options[1] unless offset >= 0 && offset < raw.length
        return binary ? BinaryValue.new(raw.byteslice(offset, 1)) : raw.is_a?(String) ? raw[offset].freeze : raw[offset]
      when 'slice', 'reverse'
        start, finish, step = name == 'reverse' ? [nil, nil, -1] : options
        step = integer(step)
        fail('ValueError', 'Slice step cannot be zero') if step == 0
        first, last = slice_bounds(raw.length, start, finish, step)
        indexes = []
        while step > 0 ? first < last : first > last
          indexes << first
          first += step
        end
        return wrap.call(raw.is_a?(Array) ? indexes.map { |offset| raw[offset] } : indexes.map { |offset| binary ? raw.byteslice(offset, 1) : raw[offset] }.join)
      when 'repeat' then return wrap.call(raw * [0, integer(options[0])].max)
      when 'index', 'index_last', 'find', 'count'
        test = options[0]
        if raw.is_a?(Array)
          if name == 'count'
            return raw.count { |item| Spoon.matches(item, test) }
          end
          offset = options[1].nil? ? raw.length : integer(options[1])
          offset = [[offset, 0].max, name == 'index_last' ? raw.length - 1 : raw.length].min
          indexes = name == 'index_last' ? offset.downto(0) : offset.upto(raw.length - 1)
          found = indexes.find { |index| Spoon.matches(raw[index], test) } || -1
        else
          test = same_sequence(value, test)
          return raw.scan(Regexp.new(Regexp.escape(test))).length if name == 'count' && !test.empty?
          return raw.length + 1 if name == 'count'
          offset = options[1].nil? ? raw.length : integer(options[1])
          offset = [[offset, 0].max, raw.length].min
          found = (name == 'index_last' ? raw.rindex(test, offset) : raw.index(test, offset)) || -1
        end
        return name == 'find' ? found >= 0 : found
      when 'chunk', 'chunk_exact'
        size = integer(options[0]); fail('ValueError', 'Chunk size must be positive') unless size > 0
        padding = options.fetch(1, OMITTED)
        unless padding.equal?(OMITTED) || raw.is_a?(Array)
          padding = binary && kind(padding) == 'number' ? binary_byte(padding) : same_sequence(value, padding)
          fail('ValueError', 'Padding must have length one') unless padding.length == 1
        end
        output = ArrayValue.new
        offset = 0
        while offset < raw.length
          part = raw[offset, size]
          if part.length < size
            break if name == 'chunk_exact'
            part += (raw.is_a?(Array) ? [padding] : padding) * (size - part.length) unless padding.equal?(OMITTED)
          end
          output << wrap.call(part)
          offset += size
        end
        return output
      end
      fail('TypeError', 'Expected text or binary') unless value.is_a?(String) || binary
      text_method(value, name, options, ctx)
    end

    def same_sequence(value, other)
      other = binary_construct(other) if value.is_a?(BinaryValue) && other.is_a?(String)
      fail('TypeError', 'Expected ' + kind(value)) unless kind(value) == kind(other)
      other.is_a?(BinaryValue) ? other.data : other
    end
  end
end

module Spoon
  class Interpreter
    SPACE = "\u0009\u000b\u000c\u0020\u00a0\u1680" + (0x2000..0x200a).map { |point| point.chr(Encoding::UTF_8) }.join + "\u202f\u205f\u3000\ufeff\n\r\u2028\u2029"

    def text_method(value, name, options, ctx)
      binary = value.is_a?(BinaryValue)
      raw = binary ? value.data : value
      wrap = ->(text) { binary ? BinaryValue.new(text) : Spoon.scalar_text(text).freeze }
      case name
      when 'lower', 'upper' then return wrap.call(raw.public_send(name == 'lower' ? :downcase : :upcase))
      when 'normalize'
        form = options[0]
        fail('TypeError', 'Normalization form must be string') unless form.is_a?(String)
        fail('ValueError', 'Invalid normalization form') unless %w[NFC NFD NFKC NFKD].include?(form)
        return raw.unicode_normalize(form.downcase.to_sym).freeze
      when 'starts_with'
        test = same_sequence(value, options[0])
        offset = [[integer(options[1]), 0].max, raw.length].min
        return raw[offset..].start_with?(test)
      when 'ends_with'
        test = same_sequence(value, options[0])
        finish = options[1].nil? ? raw.length : [[integer(options[1]), 0].max, raw.length].min
        return raw[0, finish].end_with?(test)
      when 'remove_prefix', 'remove_suffix'
        test = same_sequence(value, options[0])
        return wrap.call(name == 'remove_prefix' ? raw.delete_prefix(test) : raw.delete_suffix(test))
      when 'trim', 'trim_start', 'trim_end'
        chars = options[0].nil? ? binary ? "\t\n\v\f\r ".b : SPACE : same_sequence(value, options[0])
        first, last = 0, raw.length
        first += 1 while name != 'trim_end' && first < last && chars.include?(raw[first])
        last -= 1 while name != 'trim_start' && last > first && chars.include?(raw[last - 1])
        return wrap.call(raw[first...last])
      when 'pad_start', 'pad_end', 'center'
        width = integer(options[0])
        char = options[1].nil? ? binary ? ' '.b : ' ' : same_sequence(value, options[1])
        fail('ValueError', 'Padding must have length one') unless char.length == 1
        extra = [width - raw.length, 0].max
        left = name == 'pad_start' ? extra : name == 'pad_end' ? 0 : extra / 2 + (extra.odd? && width.odd? ? 1 : 0)
        return wrap.call(char * left + raw + char * (extra - left))
      when 'replace'
        old, replacement = options.take(2).map { |item| same_sequence(value, item) }
        count = options[2].nil? ? nil : integer(options[2])
        fail('ValueError', 'Count must be nonnegative') if count && count < 0
        replaced = 0
        return wrap.call(raw.gsub(Regexp.new(Regexp.escape(old))) { |match| count.nil? || replaced < count ? (replaced += 1; replacement) : match })
      when 'split', 'split_last', 'partition', 'partition_last'
        separator = same_sequence(value, options[0])
        fail('ValueError', 'Empty separator') if separator.empty?
        reverse = name.end_with?('_last')
        if name.start_with?('partition')
          at = reverse ? raw.rindex(separator) : raw.index(separator)
          parts = at ? [raw[0...at], separator, raw[(at + separator.length)..]] : reverse ? ['', '', raw] : [raw, '', '']
        else
          count = options[1].nil? ? nil : integer(options[1])
          fail('ValueError', 'Count must be nonnegative') if count && count < 0
          parts, rest = [], raw
          until count == 0
            at = reverse ? rest.rindex(separator) : rest.index(separator)
            break unless at
            if reverse
              parts.unshift(rest[(at + separator.length)..])
              rest = rest[0...at]
            else
              parts << rest[0...at]
              rest = rest[(at + separator.length)..]
            end
            count -= 1 if count
          end
          reverse ? parts.unshift(rest) : parts.push(rest)
        end
        return ArrayValue.new(parts.map { |part| wrap.call(part) })
      when 'encode', 'decode'
        return text_encoding(raw, options[0], name == 'decode')
      end
      fail('KeyError', 'No member: ' + name)
    end

    def round_number(value, precision = 0, mode = 'half_away_from_zero')
      precision = integer(precision)
      modes = {'half_away_from_zero' => :up, 'half_towards_zero' => :down, 'half_even' => :even}
      fail('ValueError', 'Invalid rounding mode') unless modes.key?(mode)
      return value if value.is_a?(Float) && !value.finite? || precision > 400
      return 0 if precision < -400
      value.round(precision, half: modes[mode])
    end

    def container_constraints(value, specification, ctx)
      names = type_values(specification, ctx, %w[any frozen])
      choices = names.select { |type| type.is_a?(TypeValue) }
      if !choices.empty? && !names.include?('any')
        (value.is_a?(Hash) ? value.values : value).each do |item|
          fail('TypeError', 'Content type mismatch') unless choices.include?(value_type(item))
        end
      end
      constraint = names.include?('any') ? nil : choices.empty? ? value.constraint : choices
      fail('TypeError', 'Cannot change existing content constraints') if value.constraint && value.constraint != constraint
      value.constraint = constraint
      value.locked ||= names.include?('frozen')
      value
    end

    def namespace_constraints(value, specification, ctx)
      if specification == 'frozen'
        value.locked = true
        return value
      end
      fail('TypeError', 'Expected per-key namespace constraints or frozen') unless specification.is_a?(Hash)
      fail('TypeError', 'Namespace is frozen') if value.locked
      assignments, changes = [], []
      specification.each do |key, raw|
        fail('KeyError', key) unless value.values.key?(key)
        fail('TypeError', 'Cannot redefine constraint') if value.constraints.key?(key)
        specs = type_values(raw, ctx, %w[any auto const]).map { |type| [type] }
        resolved, pending = prepare_resolved(specs, value.values[key], ctx)
        assignments << [key, resolved]
        changes.concat(pending)
      end
      commit_constraints(changes)
      value.constraints.merge!(assignments.to_h)
      value
    end
  end
end


module Spoon
  BYTE_ESCAPES = {'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\b", 'f' => "\f", '\\' => '\\', '"' => '"', '/' => '/', "'" => "'", 'v' => "\v", '0' => "\0"}.freeze
  BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'

  def self.byte_decode(text)
    output, offset = ''.b, 0
    while offset < text.length
      char = text[offset]; offset += 1
      unless char == '\\'
        output << char.b
        next
      end
      fail('ValueError', 'Incomplete escape') if offset == text.length
      tag = text[offset]; offset += 1
      if BYTE_ESCAPES.key?(tag)
        output << BYTE_ESCAPES[tag].b
        next
      end
      fail('ValueError', 'Unknown escape') unless %w[x u].include?(tag)
      size = tag == 'x' ? 2 : 4
      digits = text[offset, size]
      fail('ValueError', 'Invalid escape') unless digits && digits.length == size && /\A[0-9a-fA-F]+\z/.match?(digits)
      offset += size
      point = digits.to_i(16)
      if tag == 'x'
        output << point.chr
        next
      end
      if (0xd800..0xdbff).cover?(point)
        tail = text[offset, 6]
        fail('ValueError', 'Unpaired surrogate') unless tail && /\A\\u[0-9a-fA-F]{4}\z/.match?(tail) && (0xdc00..0xdfff).cover?(tail[2..].to_i(16))
        point = 0x10000 + ((point - 0xd800) << 10) + tail[2..].to_i(16) - 0xdc00
        offset += 6
      elsif (0xdc00..0xdfff).cover?(point)
        fail('ValueError', 'Unpaired surrogate')
      end
      output << point.chr(Encoding::UTF_8).b
    end
    output
  end

  def self.byte_encode(data)
    output, offset = ''.dup, 0
    while offset < data.bytesize
      first = data.getbyte(offset)
      width = first < 0x80 ? 1 : (0xc2..0xdf).cover?(first) ? 2 : (0xe0..0xef).cover?(first) ? 3 : (0xf0..0xf4).cover?(first) ? 4 : 0
      text = width > 0 ? data.byteslice(offset, width).dup.force_encoding(Encoding::UTF_8) : nil
      if text && text.bytesize == width && text.valid_encoding?
        output << (text == '\\' ? '\\\\' : text)
        offset += width
      else
        output << Kernel.format('\\x%02x', first)
        offset += 1
      end
    end
    output.freeze
  end

  def self.base32_encode(data)
    bits, accumulator, result = 0, 0, ''.dup
    data.each_byte do |byte|
      accumulator = (accumulator << 8) | byte
      bits += 8
      while bits >= 5
        bits -= 5
        result << BASE32_ALPHABET[(accumulator >> bits) & 31]
      end
    end
    result << BASE32_ALPHABET[(accumulator << (5 - bits)) & 31] if bits > 0
    result.ljust(((result.length + 7) / 8) * 8, '=')
  end

  def self.base32_decode(text)
    fail('ValueError', 'Invalid base32') unless text.length % 8 == 0 && /\A[A-Z2-7]*={0,6}\z/.match?(text)
    bits, accumulator, result = 0, 0, ''.b
    text.delete_suffix('=' * text.count('=')).each_char do |char|
      accumulator = (accumulator << 5) | BASE32_ALPHABET.index(char)
      bits += 5
      if bits >= 8
        bits -= 8
        result << ((accumulator >> bits) & 255).chr
      end
    end
    fail('ValueError', 'Invalid base32 padding') unless base32_encode(result) == text
    result
  end

  class Interpreter
    def binary_byte(value)
      number = integer(value)
      fail('ValueError', 'Byte out of range') unless (0..255).cover?(number)
      number.chr.b
    end

    def byte_options(options, widths)
      signed, order, width, seen = false, 'little', nil, Set.new
      options.each do |option|
        if option == 'signed'
          fail('ValueError', 'Duplicate signed option') if signed
          signed = true
          next
        end
        match = /\A(big|little)(16|32|64)?\z/.match(option)
        fail('ValueError', 'Invalid byte order option') unless match && (!match[2] || widths) && !seen.include?('order')
        order, width = match[1], match[2] && match[2].to_i / 8
        seen.add('order')
      end
      [signed, order, width]
    end

    def binary_construct(value, *options)
      fail('TypeError', 'Binary options must be strings') unless options.all? { |item| item.is_a?(String) }
      options = options.map(&:downcase)
      if value.is_a?(BinaryValue)
        fail('TypeError', 'No options for binary copy') unless options.empty?
        return BinaryValue.new(value.data)
      end
      if value.is_a?(String)
        fail('TypeError', 'Expected one encoding') if options.length > 1
        mode = options.fetch(0, 'byte_escape')
        data = case mode
               when 'byte_escape' then Spoon.byte_decode(value)
               when 'base16'
                 fail('ValueError', 'Invalid base16') unless /\A(?:[0-9a-fA-F]{2})*\z/.match?(value)
                 [value].pack('H*')
               when 'base32' then Spoon.base32_decode(value)
               when 'base64' then Base64.strict_decode64(value)
               when 'percent_encode'
                 fail('ValueError', 'Invalid percent input') unless value.ascii_only? && !/%(?![0-9a-fA-F]{2})/.match?(value)
                 value.gsub(/%[0-9a-fA-F]{2}/) { |escape| escape[1..].to_i(16).chr }.b
               else value.encode(Spoon.text_codec(mode)).b
               end
        return BinaryValue.new(data)
      end
      number = integer(value)
      signed, order, width = byte_options(options, true)
      fail('ValueError', 'Negative value requires signed') if number < 0 && !signed
      width ||= [1, ((number >= 0 ? number.bit_length + (signed ? 1 : 0) : (~number).bit_length + 1) + 7) / 8].max
      minimum = signed ? -(1 << (width * 8 - 1)) : 0
      maximum = 1 << (width * 8 - (signed ? 1 : 0))
      fail('OverflowError', 'Integer does not fit') unless number >= minimum && number < maximum
      data = Array.new(width) { |index| (number >> (index * 8)) & 255 }
      data.reverse! if order == 'big'
      BinaryValue.new(data.pack('C*'))
    rescue EncodingError, ArgumentError => error
      fail('ValueError', error.message)
    end

    def binary_number(value, *options)
      fail('ValueError', 'At most eight bytes can be converted to number') if value.length > 8
      fail('TypeError', 'Options must be strings') unless options.all? { |item| item.is_a?(String) }
      signed, order, = byte_options(options.map(&:downcase), false)
      bytes = value.data.bytes
      bytes.reverse! if order == 'little'
      number = bytes.reduce(0) { |result, byte| (result << 8) | byte }
      number -= 1 << (bytes.length * 8) if signed && !bytes.empty? && bytes[0] >= 128
      number
    end

    def binary_string(value, mode = 'byte_escape')
      fail('TypeError', 'Encoding must be string') unless mode.is_a?(String)
      case mode.downcase
      when 'byte_escape' then Spoon.byte_encode(value.data)
      when 'base16' then value.data.unpack1('H*')
      when 'base32' then Spoon.base32_encode(value.data)
      when 'base64' then Base64.strict_encode64(value.data)
      when 'percent_encode'
        value.data.bytes.map { |byte| byte < 128 && /[a-zA-Z0-9._~-]/.match?(byte.chr) ? byte.chr : Kernel.format('%%%02X', byte) }.join
      else Spoon.scalar_text(value.data.dup.force_encoding(Spoon.text_codec(mode)))
      end.freeze
    rescue EncodingError, ArgumentError => error
      fail('ValueError', error.message)
    end

    def scalar(value, target, *options)
      return target == 'number' ? binary_number(value, *options) : binary_string(value, *options) if value.is_a?(BinaryValue)
      if options.empty?
        return Spoon.display(value).freeze if target == 'string'
        return value if kind(value) == 'number'
        return value ? 1 : 0 if kind(value) == 'boolean'
        if value.is_a?(String)
          return Float::INFINITY if value == 'Infinity'
          return -Float::INFINITY if value == '-Infinity'
          return Float::NAN if value == 'NaN'
          return JSON.parse(value) if /\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?\z/.match?(value)
        end
        fail('TypeError', "Cannot convert #{kind(value)} to #{target}")
      end
      fail('TypeError', 'Expected one conversion format') unless options.length == 1 && options[0].is_a?(String)
      mode = options[0].downcase
      if target == 'number' && value.is_a?(String)
        if mode == 'unicode'
          fail('ValueError', 'Expected one Unicode code point') unless value.length == 1
          return value.ord
        end
        base, prefix, digits = {'hex' => [16, 'x', '[0-9a-fA-F]+'], 'oct' => [8, 'o', '[0-7]+'], 'bin' => [2, 'b', '[01]+']}[mode]
        if base
          fail('ValueError', 'Invalid prefixed integer') unless Regexp.new('\\A[+-]?0[' + prefix + prefix.upcase + ']' + digits + '\\z').match?(value)
          return Integer(value, base)
        end
      elsif target == 'string' && kind(value) == 'number'
        number = integer(value)
        if mode == 'unicode'
          fail('ValueError', 'Invalid Unicode code point') unless (0..0x10ffff).cover?(number) && !(0xd800..0xdfff).cover?(number)
          return number.chr(Encoding::UTF_8).freeze
        end
        base, prefix = {'hex' => [16, '0x'], 'oct' => [8, '0o'], 'bin' => [2, '0b']}[mode]
        return ((number < 0 ? '-' : '') + prefix + number.abs.to_s(base)).freeze if base
      end
      fail('ValueError', 'Unsupported conversion format')
    end
  end
end

module Spoon
  class InitializationHook
    include ReferenceIdentity
    def initialize(owner, type: false, implementation: nil)
      @owner, @type, @implementation = owner, type, implementation
    end

    def vm_call(vm, arguments, keywords, ctx)
      required = @type ? arguments.length == 1 && keywords.empty? : !arguments.empty?
      target = arguments[0]
      frame = required && vm.initializations[target.object_id]
      valid_owner = false
      if frame
        current = frame[:type].root
        while current
          valid_owner ||= current.equal?(@owner)
          current = current.base
        end
      end
      unless frame && frame[:kind] == (@type ? :type : :instance) && !frame[:done] && valid_owner
        Spoon.fail('TypeError', 'Invalid or repeated initialization')
      end
      if @implementation
        vm.call(@implementation, arguments, keywords, ctx)
      elsif !@type
        Spoon.fail('TypeError', 'init requires positional arguments') unless keywords.empty?
        value = vm.builtin_construct(@owner, arguments.drop(1), ctx)
        if target.is_a?(Instance)
          target.payload = value
        elsif target.is_a?(Array) || target.is_a?(Hash)
          target.replace(value)
          target.constraint, target.locked = value.constraint, value.locked
        else
          target.values, target.constraints, target.locked = value.values, value.constraints, value.locked
        end
      end
      frame[:done] = true
      target
    end
  end

  class Interpreter
    def builtin_construct(type, arguments, ctx)
      name = type.name
      if name == 'type'
        fail('TypeError', 'type requires one value') unless arguments.length == 1
        return value_type(arguments[0])
      end
      defaults = {'null' => nil, 'boolean' => false, 'number' => 0, 'string' => '', 'binary' => BinaryValue.new, 'array' => ArrayValue.new, 'object' => ObjectValue.new, 'namespace' => nil}
      if arguments.empty?
        fail('TypeError', name + ' requires initialization arguments') unless defaults.key?(name)
        arguments = [defaults[name]]
      end
      value = arguments[0]
      case name
      when 'namespace'
        fail('TypeError', 'Invalid namespace arguments') unless arguments.length <= 2 && (value.nil? || value.is_a?(Hash) || value.is_a?(Namespace))
        result = Namespace.new(value.is_a?(Namespace) ? value : nil)
        result.values.merge!(value) if value.is_a?(Hash)
        namespace_constraints(result, arguments[1], ctx) if arguments.length == 2
        result
      when 'array', 'object'
        fail('TypeError', 'Invalid container arguments') unless arguments.length <= 2
        result = if name == 'array'
                   ArrayValue.new(value.is_a?(Array) ? value : value.is_a?(String) ? value.each_char.to_a : iterate(value, ctx).to_a)
                 else
                   value.is_a?(Hash) ? ObjectValue.new(value) : object_update(ObjectValue.new, value, ctx)
                 end
        result.constraint, result.locked = value.constraint, value.locked if (value.is_a?(ArrayValue) || value.is_a?(ObjectValue)) && Spoon.kind(value) == name
        container_constraints(result, arguments[1], ctx) if arguments.length == 2
        result
      when 'binary' then binary_construct(*arguments)
      when 'number', 'string' then scalar(value, name, *arguments.drop(1))
      when 'native'
        fail('TypeError', 'native requires one value') unless arguments.length == 1
        value.is_a?(Native) ? value : callable?(value) ? native_callback(value, ctx) : Native.new(outgoing(value))
      else
        fail('TypeError', 'Expected one value') unless arguments.length == 1
        value = value.payload if value.is_a?(Instance)
        return value if kind(value) == name
        if name == 'boolean' && %w[null boolean number string array object].include?(kind(value))
          return false if value.nil? || value.equal?(false) || value == 0 || value.respond_to?(:empty?) && value.empty?
          return true
        end
        fail('TypeError', "Cannot convert #{kind(value)} to #{name}")
      end
    end

    def construct_type(type, arguments, keywords, ctx)
      if type.builtin && type.base.nil?
        fail('TypeError', 'Constructors require positional arguments') unless keywords.empty?
        return builtin_construct(type, arguments, ctx)
      end
      root = type.root
      target = case root.name
               when 'array' then ArrayValue.new
               when 'object' then ObjectValue.new
               when 'namespace' then Namespace.new
               else Instance.new(type, nil)
               end
      target.type_object = type
      frame = {kind: :instance, type: type, done: false}
      initializations[target.object_id] = frame
      begin
        call(type.members.fetch('init'), [target, *arguments], keywords, ctx)
        call(root.members.fetch('init'), [target], {}, ctx) unless frame[:done]
        target
      ensure
        initializations.delete(target.object_id)
      end
    end

    def copy_members(value, memo = {})
      return memo[value.object_id] if memo.key?(value.object_id)
      result = case value
               when Instance then Instance.new(value.type_object, nil)
               when Namespace then Namespace.new(value.parent)
               when Array then ArrayValue.new
               when Hash then ObjectValue.new
               else return value
               end
      memo[value.object_id] = result
      if value.is_a?(Instance)
        result.payload = copy_members(value.payload, memo)
      elsif value.is_a?(Namespace)
        result.values = copy_members(value.values, memo)
        result.constraints = copy_members(value.constraints, memo)
        result.locked, result.type_object, result.document, result.location = value.locked, value.type_object, value.document, value.location
      else
        value.is_a?(Array) ? value.each { |item| result << copy_members(item, memo) } : value.each { |key, item| result[key] = copy_members(item, memo) }
        result.constraint, result.locked, result.type_object = value.constraint, value.locked, value.type_object if value.respond_to?(:constraint)
      end
      result
    end

    def define_type(arguments, ctx, extension: false)
      fail('TypeError', 'type requires name, base, definition code') unless arguments.length == 3
      name = evaluate(arguments[0], ctx)
      fail('TypeError', 'Invalid type definition') unless name.is_a?(String) && !name.empty? && !syntax.include?(name)
      fail('TypeError', 'Cannot replace this type name') if ctx.scope.global_scope.values.key?(name) || extension && types.key?(name)
      base = resolve_type(evaluate(arguments[1], ctx), ctx)
      initial = copy_members(base.members)
      local = ctx.with(scope: Namespace.new(ctx.scope), previous: initial, in_function: true)
      code = arguments[2]
      fail('TypeError', 'type requires definition code') unless extension || code.is_a?(Array)
      begin
        options = extension ? code.call(initial) : sequence(code, local)
      rescue ReturnSignal => signal
        options = signal.value
      end
      fail('TypeError', 'Type definition must return object') unless options.is_a?(Hash)
      fail('TypeError', 'Reserved type information') if options.keys.any? { |key| TYPE_INFO.key?(key) }
      type = TypeValue.new(name)
      type.base, type.module_name, type.builtin = base, module_name, extension
      type.operations = base.operations.dup
      type.members = ObjectValue.new(options)
      %w[init init_type].each do |key|
        type.members[key] = base.members[key] unless type.members.key?(key)
        fail('TypeError', key + ' must be callable') unless callable?(type.members[key])
        type.members[key] = InitializationHook.new(type, type: key == 'init_type', implementation: type.members[key]) if extension
      end
      frame = {kind: :type, type: type, done: false}
      initializations[type.object_id] = frame
      begin
        call(type.members.fetch('init_type'), [type], {}, ctx)
        call(type.root.members.fetch('init_type'), [type], {}, ctx) unless frame[:done]
      ensure
        initializations.delete(type.object_id)
      end
      fail('TypeError', 'Cannot replace this type name') if ctx.scope.global_scope.values.key?(name) || extension && types.key?(name)
      types[name] = type
      ctx.scope.global_scope.values[name] = type
      context.scope.global_scope.values[name] = type if extension
      type
    end
  end
end

module Spoon
  def self.formatted(template = nil, *values)
    fail('TypeError', 'Expected a format string') unless template.is_a?(String)
    selected, index, positional = [], 0, nil
    adapted = template.gsub(/%%|%(?:([0-9]+)\$)?([-+0]*[0-9]*(?:\.[0-9]+)?[dioxXeEfFgGcs])|%/) do |match|
      next '%%' if match == '%%'
      position, spec = Regexp.last_match.captures
      fail('ValueError', 'Invalid format') unless spec
      explicit = !position.nil?
      fail('ValueError', 'Cannot mix positional and sequential formats') unless positional.nil? || positional == explicit
      positional = explicit
      at = explicit ? position.to_i - 1 : index
      index += 1 unless explicit
      fail('TypeError', 'Format argument index out of range') unless at >= 0 && at < values.length
      value = values[at]
      if 'dioxXeEfFgG'.include?(spec[-1])
        fail('TypeError', 'Numeric format requires a number') unless kind(value) == 'number'
      elsif spec.end_with?('c')
        if value.is_a?(String)
          fail('TypeError', '%c requires one character') unless value.length == 1
        else
          point = integer(value)
          fail('ValueError', 'Invalid Unicode code point') unless (0..0x10ffff).cover?(point) && !(0xd800..0xdfff).cover?(point)
        end
      end
      selected << (spec.end_with?('s') ? display(values[at]) : values[at])
      '%' + spec
    end
    fail('TypeError', 'Extra arguments') if !positional && index != values.length
    scalar_text(Kernel.sprintf(adapted, *selected))
  rescue ArgumentError, RangeError => error
    fail('ValueError', error.message)
  rescue TypeError => error
    fail('TypeError', error.message)
  end
end

module Spoon
  HTML_NAMES = {"lt;" => "<", "gt;" => ">", "amp;" => "&", "quot;" => "\"", "apos;" => "'", "nbsp;" => " ", "copy;" => "©", "reg;" => "®", "yen;" => "¥"}.freeze
end

module Spoon
  HTML_LEGACY = {
    0x80 => 0x20ac, 0x82 => 0x201a, 0x83 => 0x0192, 0x84 => 0x201e,
    0x85 => 0x2026, 0x86 => 0x2020, 0x87 => 0x2021, 0x88 => 0x02c6,
    0x89 => 0x2030, 0x8a => 0x0160, 0x8b => 0x2039, 0x8c => 0x0152,
    0x8e => 0x017d, 0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201c,
    0x94 => 0x201d, 0x95 => 0x2022, 0x96 => 0x2013, 0x97 => 0x2014,
    0x98 => 0x02dc, 0x99 => 0x2122, 0x9a => 0x0161, 0x9b => 0x203a,
    0x9c => 0x0153, 0x9e => 0x017e, 0x9f => 0x0178
  }.freeze

  def self.html_unescape(text)
    text.gsub(/&(?:#[xX][0-9a-fA-F]+;?|#[0-9]+;?|[a-zA-Z][a-zA-Z0-9]*;)/) do |reference|
      body = reference[1..]
      if body.start_with?('#')
        hexadecimal = body[1]&.downcase == 'x'
        digits = body[(hexadecimal ? 2 : 1)..].delete_suffix(';').sub(/\A0+/, '')
        number = digits.length > (hexadecimal ? 6 : 7) ? 0x110000 : digits.to_i(hexadecimal ? 16 : 10)
        number = 0xfffd if number == 0 || number > 0x10ffff || (0xd800..0xdfff).cover?(number)
        next HTML_LEGACY.fetch(number, number).chr(Encoding::UTF_8)
      end
      HTML_NAMES.fetch(body, reference)
    end.freeze
  end

  class Interpreter
    def text_encoding(text, mode = 'unicode_escape', decode = false)
      fail('TypeError', 'Encoding must be string') unless mode.is_a?(String)
      case mode.downcase
      when 'html_escape'
        return Spoon.html_unescape(text) if decode
        text.each_char.map { |char| char.ord > 127 || "&<>\"'".include?(char) ? Kernel.format('&#x%X;', char.ord) : char }.join.freeze
      when 'unicode_escape'
        if decode
          # JSON's quoted-string escape grammar; Reader allows other JSON5 escapes.
          value = JSON.parse('"' + text + '"')
          return Spoon.scalar_text(value).freeze
        end
        JSON.generate(text)[1...-1].each_char.map do |char|
          point = char.ord
          if point > 0xffff
            point -= 0x10000
            Kernel.format('\\u%04x\\u%04x', 0xd800 + (point >> 10), 0xdc00 + (point & 1023))
          elsif point >= 127
            Kernel.format('\\u%04x', point)
          else char
          end
        end.join.freeze
      when 'percent_encode'
        decode ? binary_string(binary_construct(text, 'percent_encode'), 'utf-8') : binary_string(binary_construct(text, 'utf-8'), 'percent_encode')
      else fail('ValueError', 'Unknown string encoding')
      end
    rescue JSON::ParserError, EncodingError => error
      fail('ValueError', error.message)
    end
  end
end

module Spoon
  def self.dumps(value, indent: nil, ensure_ascii: false)
    fail('ValueError', 'indent must be a nonnegative integer or nil') unless indent.nil? || indent.is_a?(Integer) && indent >= 0
    options = {allow_nan: true, ascii_only: ensure_ascii}
    return JSON.generate(value, options).freeze if indent.nil?
    JSON.pretty_generate(value, **options, indent: ' ' * indent, space: ' ', object_nl: "\n", array_nl: "\n").freeze
  end

  class Interpreter
    def validate_code(value, active = Set.new)
      Spoon.scalar_text(value) if value.is_a?(String)
      return if value.nil? || [true, false].any? { |item| item.equal?(value) } || value.is_a?(String) || value.is_a?(Integer) || value.is_a?(Float)
      fail('TypeError', 'to_json_code must return JSON code') unless value.is_a?(Array) || value.is_a?(Hash)
      fail('ValueError', 'Circular JSON code') if active.include?(value.object_id)
      active.add(value.object_id)
      begin
        value.each_key { |key| fail('TypeError', 'JSON keys must be strings') unless key.is_a?(String); Spoon.scalar_text(key) } if value.is_a?(Hash)
        (value.is_a?(Hash) ? value.values : value).each { |item| validate_code(item, active) }
      ensure
        active.delete(value.object_id)
      end
    end

    def type_reference(type) = type.module_name ? [type.module_name, type.name] : [type.name]

    def json_code(value, serialize, ctx)
      type = value_type(value)
      custom = type && type.base
      raw = value.is_a?(Instance) ? value.payload : value
      name = type ? type.root.name : kind(raw)
      child = lambda do |item, mode = serialize|
        call(member(item, 'to_json_code', '.', ctx), [item, mode], {}, ctx)
      end
      code = lambda do |arguments|
        result = ArrayValue.new([*type_reference(type), '@', *arguments])
        serialize ? result : ArrayValue.new([':', result])
      end
      return Spoon.display(value) if %w[function type iterator stream native].include?(name)
      return code.call([raw.pattern, raw.flags]) if name == 'regexp'
      fail('ValueError', 'Cannot serialize a cycle') if json_active.include?(value.object_id)
      json_active.add(value.object_id)
      begin
        if %w[array object namespace].include?(name)
          mode = custom || name == 'namespace' || raw.respond_to?(:constraint) && raw.constraint || raw.respond_to?(:locked) && raw.locked ? true : serialize
          if name == 'array'
            body = ArrayValue.new(raw.map { |item| child.call(item, mode) })
            if mode && body[0].is_a?(String)
              body.unshift('')
            elsif !mode && %w[spoon :].include?(raw[0])
              body = ArrayValue.new([':', ArrayValue.new(['', *raw.map { |item| child.call(item, true) }])])
            end
          else
            contents = name == 'namespace' ? raw.values : raw
            body = ObjectValue.new(contents.to_h { |key, item| [key, child.call(item, mode)] })
          end
          spec = if name == 'namespace'
                   ObjectValue.new(raw.constraints.reject { |_, specs| specs.empty? }.to_h do |key, specs|
                     [key, ArrayValue.new(['', *specs.map { |item| item[0].is_a?(String) ? item[0] : type_reference(item[0]) }])]
                   end)
                 elsif raw.constraint
                   ArrayValue.new(['', *raw.constraint.map { |item| item.is_a?(String) ? item : type_reference(item) }])
                 end
          if raw.locked
            if name == 'namespace'
              created = ArrayValue.new([*type_reference(type), '@', body, spec])
              result = ArrayValue.new([':', created, '.', 'set_type', '@', 'frozen'])
              return serialize ? result : ArrayValue.new([':', result])
            end
            spec = ArrayValue.new([*(spec || ['']), 'frozen'])
          end
          return code.call(spec ? [body, spec] : [body]) if custom || name == 'namespace' || spec
          return body
        end
        return code.call([Spoon.byte_encode(raw.data)]) if name == 'binary'
        return code.call([raw]) if custom
        if name == 'number' && raw.is_a?(Float) && !raw.finite? && !serialize
          return ArrayValue.new([':', ArrayValue.new(['number', '@', raw.nan? ? 'NaN' : raw.positive? ? 'Infinity' : '-Infinity'])])
        end
        raw
      ensure
        json_active.delete(value.object_id)
      end
    end

    def format_template(template, ctx)
      result, offset, pairs = ''.dup, 0, {'{' => '}', '[' => ']', '(' => ')'}
      while offset < template.length
        if %w[{{ }}].include?(template[offset, 2])
          result << template[offset]; offset += 2
          next
        end
        fail('SyntaxError', 'Unmatched } in template') if template[offset] == '}'
        unless template[offset] == '{'
          result << template[offset]; offset += 1
          next
        end
        start, stack, quote = offset, ['}'], nil
        offset += 1
        while offset < template.length && !stack.empty?
          char = template[offset]
          if quote
            if char == '\\'
              offset += 2
              next
            end
            quote = nil if char == quote
          elsif ['"', "'"].include?(char)
            quote = char
          elsif template[offset, 2] == '//'
            offset = template.index("\n", offset + 2) || template.length
            next
          elsif template[offset, 2] == '/*'
            ending = template.index('*/', offset + 2)
            fail('SyntaxError', 'Unterminated template comment') unless ending
            offset = ending + 2
            next
          elsif pairs.key?(char)
            stack << pairs[char]
          elsif '})]'.include?(char)
            fail('SyntaxError', 'Mismatched template delimiters') unless stack.pop == char
          end
          offset += 1
        end
        fail('SyntaxError', 'Unclosed template expression') unless stack.empty?
        result << Spoon.display(evaluate(Spoon.loads(template[start...offset]), ctx))
      end
      result.freeze
    end
  end
end

module Spoon
  @registered_modules = {}
  @module_registration_lock = Mutex.new

  def self.register_module(path, implementation)
    fail('TypeError', 'Module must define spoon_setup') unless implementation.respond_to?(:spoon_setup)
    @module_registration_lock.synchronize { @registered_modules[File.expand_path(path)] = implementation }
    implementation
  end

  def self.registered_module(path)
    @module_registration_lock.synchronize { @registered_modules[File.expand_path(path)] }
  end

  def self.import_bindings(tokens)
    tokens, result = tokens.dup, []
    if tokens[0].is_a?(String)
      name = tokens.shift
      if name == '*'
        fail('SyntaxError', 'Expected * => [destination]') unless tokens.length == 2 && tokens[0] == '=>' && tokens[1].is_a?(Array)
        parse_target(tokens[1])
        return [['*', tokens[1]]]
      end
      fail('SyntaxError', 'Invalid import binding') if name == '=>'
      parse_target([name])
      result << [nil, [name]]
    end
    unless tokens.empty?
      fail('SyntaxError', 'Expected named import list') unless tokens.length == 1 && tokens[0].is_a?(Array)
      names, offset = tokens[0], 0
      while offset < names.length
        name = names[offset]; offset += 1
        fail('SyntaxError', 'Expected export name') unless name.is_a?(String) && !%w[* =>].include?(name)
        destination = [name]
        if names[offset] == '=>'
          offset += 1
          fail('SyntaxError', 'Expected import destination') unless names[offset].is_a?(Array)
          destination = names[offset]; offset += 1
        end
        parse_target(destination)
        result << [name, destination]
      end
    end
    result
  end

  class ExportFunction
    include ReferenceIdentity
    attr_reader :parameters, :syntax
    def initialize(parameters, result, syntax, implementation)
      @parameters, @result, @syntax, @implementation = parameters, result, syntax, implementation
    end

    def vm_call(vm, arguments, keywords, ctx)
      interface = Interface.new(vm, ctx)
      if syntax
        result = @implementation.call(interface, arguments)
      else
        values = vm.argument_values(parameters, arguments, keywords, ctx)
        changes, modes = [], {}
        parameters.each do |parameter|
          specs = vm.resolve_specs(parameter.types, ctx, allowed: %w[any auto const frozen async_function])
          modes[parameter.name] = specs.any? { |spec| spec[0] == 'async_function' } ? 'async' : 'sync'
          converted = specs.map { |spec| [spec[0] == 'async_function' ? vm.types['function'] : spec[0], *spec.drop(1)] }
          changes.concat(vm.prepare_resolved(converted, values[parameter.name], ctx)[1])
        end
        vm.commit_constraints(changes)
        # Export blocks receive values in the declared order, with Ruby's * / ** conventions.
        positional, named = [], {}
        parameters.each do |parameter|
          value = values[parameter.name]
          convert = ->(item) { vm.callable?(item) && !item.is_a?(Native) ? vm.native_callback(item, ctx, mode: modes[parameter.name]).value : vm.outgoing(item, ctx) }
          case parameter.option
          when '*' then positional.concat(value.map { |item| convert.call(item) })
          when '**' then named.merge!(value.to_h { |key, item| [key.to_sym, convert.call(item)] })
          else positional << convert.call(value)
          end
        end
        result = @implementation.call(interface, *positional, **named)
      end
      result = vm.normalized(result)
      vm.check_types(@result, result, ctx)
      result
    rescue StandardError => error
      raise if error.is_a?(SpoonError)
      raise SpoonError.new('NativeError', Native.new(error))
    end
  end

  class Interface
    attr_reader :vm, :context, :exports
    def initialize(vm, context, exports = nil)
      @vm, @context, @exports = vm, context, exports
    end

    def environ = Spoon.readonly(vm.outgoing(vm.host.environ(context), context))
    define_method(:SpoonError) { Spoon::SpoonError }

    def export_function(name, arguments, result: [], option: nil, &implementation)
      Spoon.fail('ValueError', 'Unknown export options') unless option.nil? || option.empty?
      Spoon.fail('TypeError', 'Registration requires setup interface and implementation') unless exports && implementation
      parameters = Spoon.parse_parameters(arguments, vm.types.keys)
      parameters.each { |parameter| parameter.default = Immediate.new(vm.evaluate(parameter.default, context)) if parameter.has_default }
      parser = Parser.new(result, vm.types.keys)
      result_types = parser.types; parser.finish
      Spoon.fail('TypeError', 'Return inference is forbidden') if result_types.any? { |spec| spec[0] == 'auto' }
      exports.values[name] = ExportFunction.new(parameters, result_types, false, implementation)
    end

    def export_syntax(name, option: nil, &implementation)
      Spoon.fail('ValueError', 'Unknown export options') unless option.nil? || option.empty?
      Spoon.fail('TypeError', 'Registration requires setup interface and implementation') unless exports && implementation
      exports.values[name] = ExportFunction.new([], [], true, implementation)
    end

    def export_type(name, base, &implementation)
      Spoon.fail('TypeError', 'Registration requires setup interface and callback') unless exports && implementation
      definition = ->(members) { implementation.call(self, members) }
      exports.values[name] = vm.define_type([name, Immediate.new(vm.evaluate(base, context)), definition], context, extension: true)
    end

    def call(function, *arguments)
      Spoon.fail('TypeError', 'Expected callback function') unless function.respond_to?(:call)
      function.call(*arguments)
    end

    def run(*code) = vm.sequence(code, context.with)
    def eval(*code) = vm.sequence(code, context.with(scope: Namespace.new(context.scope)))
    def json_parse(value, options = {}) = vm.syntax_call('json_parse', [Immediate.new(value), Immediate.new(options)], context)
    def json_stringify(value, options = {}) = vm.syntax_call('json_stringify', [Immediate.new(vm.normalized(value)), Immediate.new(options)], context)
    def json_serialize(value, options = {}) = vm.syntax_call('json_serialize', [Immediate.new(vm.normalized(value)), Immediate.new(options)], context)

    %w[null boolean number string array object binary native].each do |type|
      define_method('to_' + type) do |*arguments|
        Spoon.fail('TypeError', 'Expected one value') if arguments.length > 1 || type == 'native' && arguments.empty?
        default = {'null' => nil, 'boolean' => false, 'number' => 0, 'string' => '', 'array' => [], 'object' => {}, 'binary' => BinaryValue.new}[type]
        value = arguments.empty? ? default : arguments[0]
        next Native.new(vm.outgoing(value, context)) if type == 'native'
        result = vm.normalized(value)
        Spoon.fail('TypeError', 'Expected host ' + type) unless Spoon.kind(result) == type
        result
      end
    end
  end

  class Interpreter
    def incoming(value)
      case value
      when nil, true, false, Integer, Float, Native, ExportFunction, TypeValue, Instance, ArrayValue, ObjectValue, BinaryValue then value
      when String
        value.encoding == Encoding::ASCII_8BIT ? BinaryValue.new(value) : Spoon.scalar_text(value).dup.freeze
      else Native.new(value)
      end
    end

    def normalized(value, memo = {})
      value = value.value if value.is_a?(Native)
      return value if value.is_a?(ArrayValue) || value.is_a?(ObjectValue)
      return memo[value.object_id] if memo.key?(value.object_id)
      if value.is_a?(Array)
        result = ArrayValue.new
        memo[value.object_id] = result
        value.each { |item| result << normalized(item, memo) }
        result.locked = value.frozen?
        result
      elsif value.is_a?(Hash) && value.keys.all? { |key| key.is_a?(String) }
        result = ObjectValue.new
        memo[value.object_id] = result
        value.each { |key, item| result[Spoon.scalar_text(key)] = normalized(item, memo) }
        result
      else incoming(value)
      end
    end

    def outgoing(value, ctx = context, memo = {})
      return value.value if value.is_a?(Native)
      return value.data.dup if value.is_a?(BinaryValue)
      return value.dup if value.is_a?(String)
      return value if value.nil? || value.equal?(true) || value.equal?(false) || value.is_a?(Integer) || value.is_a?(Float)
      return memo[value.object_id] if memo.key?(value.object_id)
      if value.is_a?(Array)
        result = []; memo[value.object_id] = result
        value.each { |item| result << outgoing(item, ctx, memo) }
        value.respond_to?(:locked) && value.locked ? result.freeze : result
      elsif value.is_a?(Hash)
        result = {}; memo[value.object_id] = result
        value.each { |key, item| result[key] = outgoing(item, ctx, memo) }
        result
      elsif value.is_a?(Instance) || value.is_a?(TypeValue) || value.is_a?(ExportFunction)
        value
      else nil
      end
    end

    def native_callback(function, ctx, mode: 'sync', clauses: {})
      return function if function.is_a?(Native) && function.value.respond_to?(:call)
      fail('TypeError', 'Expected callback function') unless callable?(function)
      @callback_cache ||= {}
      key = [function.object_id, mode]
      return Native.new(@callback_cache[key]) if clauses.empty? && @callback_cache.key?(key)
      captured = ctx.with
      callback = lambda do |*arguments, **keywords|
        invoke = lambda do
          @execution_lock.synchronize do
            local = captured.with(scope: Namespace.new(captured.scope), previous: nil, in_function: true, loop_depth: 0)
            begin
              begin
                begin
                  result = call(function, arguments.map { |item| incoming(item) }, keywords.to_h { |key, item| [key.to_s, incoming(item)] }, local)
                  local.previous = result
                  outgoing(result, local)
                rescue SpoonError => error
                  raise unless clauses.key?('catch')
                  outgoing(sequence(clauses['catch'], local.with(error: error, previous: error.value)), local)
                end
              ensure
                sequence(clauses['finally'], local) if clauses.key?('finally')
              end
            rescue ReturnSignal => signal
              outgoing(signal.value, local)
            end
          end
        end
        if mode == 'sync'
          invoke.call
        else
          Thread.new { Thread.current.report_on_exception = false; invoke.call }
        end
      end
      @callback_cache[key] = callback if clauses.empty?
      Native.new(callback)
    end

    def native_member(value, key, mode, ctx)
      raw = value.value
      if mode == '...'
        fail('KeyError', 'Unknown native type member') unless METHOD_SIGNATURES['native'].key?(key)
        return MethodFunction.new('native', key)
      end
      if mode == '.'
        fail('TypeError', 'Attribute name must be string') unless key.is_a?(String)
        return incoming(raw.const_get(key, false)) if raw.is_a?(Module) && /\A[A-Z]/.match?(key) && raw.const_defined?(key, false)
        return Native.new(raw.public_method(key)) if raw.respond_to?(key)
        fail('NativeError', 'No public host member: ' + key)
      end
      fail('TypeError', 'Native key must be number, string or native') unless key.is_a?(Native) || %w[number string].include?(kind(key))
      incoming(raw[outgoing(key, ctx)])
    rescue StandardError => error
      raise if error.is_a?(SpoonError)
      raise SpoonError.new('NativeError', Native.new(error))
    end

    def native_write(value, key, mode, data)
      fail('TypeError', 'Native type members are read-only') if mode == '...'
      if mode == '.'
        fail('TypeError', 'Attribute name must be string') unless key.is_a?(String)
        value.value.public_send(key + '=', outgoing(data))
      else
        fail('TypeError', 'Invalid native key') unless key.is_a?(Native) || %w[number string].include?(kind(key))
        value.value[outgoing(key)] = outgoing(data)
      end
      data
    rescue StandardError => error
      raise if error.is_a?(SpoonError)
      raise SpoonError.new('NativeError', Native.new(error))
    end

    def native_syntax(name, arguments, ctx)
      if name == 'native_eval'
        fail('TypeError', 'native_eval expects one string') unless arguments.length == 1
        source = evaluate(arguments[0], ctx)
        fail('TypeError', 'native_eval expects one string') unless source.is_a?(String)
        return Native.new(TOPLEVEL_BINDING.eval(source))
      end
      if name == 'native_callback'
        arguments = arguments.dup
        mode = %w[sync async].include?(arguments[0]) ? arguments.shift : 'sync'
        fail('TypeError', 'Missing callback') if arguments.empty?
        function = evaluate(arguments.shift, ctx)
        fail('SyntaxError', 'Invalid callback clauses') unless arguments.length.even?
        clauses = {}
        arguments.each_slice(2) do |key, code|
          fail('SyntaxError', 'Invalid callback clause') unless %w[catch finally].include?(key) && !clauses.key?(key) && !clauses.key?('finally') && code.is_a?(Array)
          clauses[key] = code
        end
        return native_callback(function, ctx, mode: mode, clauses: clauses)
      end
      fail('TypeError', 'native_import expects module') if arguments.empty?
      module_name = evaluate(arguments[0], ctx)
      fail('TypeError', 'Module name must be string') unless module_name.is_a?(String)
      bindings = Spoon.import_bindings(arguments.drop(1))
      value, identified = host.load_native(self, module_name, ctx)
      assignments = bindings.map do |source, destination|
        if value.is_a?(Namespace)
          key = source || '$default'
          item = key == '*' ? value : value.values.fetch(key) { fail('KeyError', key) }
        else
          fail('ImportError', 'Ruby require has no module object; specify export names') if (source.nil? || source == '*') && !identified
          item = source.nil? || source == '*' ? value : native_member(value, source, '.', ctx)
        end
        [destination, item]
      end
      assignments.each { |destination, item| write(reference(Spoon.parse_target(destination), ctx, assignment: true), item, ctx) }
      identified ? value : nil
    rescue StandardError, LoadError, SyntaxError => error
      raise if error.is_a?(SpoonError)
      raise SpoonError.new('NativeError', Native.new(error))
    end
  end
end

module Spoon
  class RuntimeStopped < Exception
    attr_reader :error
    def initialize(error) = @error = error
  end

  def self.http_form_scalar(value)
    value = value.payload if value.is_a?(Instance)
    return scalar_text(value) if value.is_a?(String)
    return 'null' if value.nil?
    return value ? 'true' : 'false' if value.equal?(true) || value.equal?(false)
    fail('TypeError', 'HTTP form values must be string, number, boolean or null') unless value.is_a?(Integer) || value.is_a?(Float)
    return '0' if value == 0
    return value.nan? ? 'NaN' : value.positive? ? 'Infinity' : '-Infinity' if value.is_a?(Float) && !value.finite?
    text = value.to_s.downcase
    sign = text.start_with?('-') ? '-' : ''
    text = text.delete_prefix('-')
    coefficient, _, exponent = text.partition('e')
    first, _, rest = coefficient.partition('.')
    digits = first + rest
    position = first.length + exponent.to_i
    result = if position <= 0
               '0.' + '0' * -position + digits
             elsif position >= digits.length
               digits + '0' * (position - digits.length)
             else
               digits[0...position] + '.' + digits[position..]
             end
    result = result.sub(/0+\z/, '').delete_suffix('.') if result.include?('.')
    sign + result
  end

  def self.http_form_encode(value)
    fail('TypeError', 'HTTP form data must be an object with string keys') unless value.is_a?(Hash) && value.keys.all? { |key| key.is_a?(String) }
    component = lambda do |text|
      scalar_text(text).encode(Encoding::UTF_8).bytes.map do |byte|
        byte == 32 ? '+' : byte < 128 && /[a-zA-Z0-9._~-]/.match?(byte.chr) ? byte.chr : Kernel.format('%%%02X', byte)
      end.join
    end
    value.map { |key, item| component.call(key) + '=' + component.call(http_form_scalar(item)) }.join('&')
  end

  class Host
    State = Struct.new(:modules, :module_names, :loading, :pending, :fatal, :secondary, :pumping, :cleanup, :execution_lock, keyword_init: true)
    attr_accessor :state
    attr_reader :vm
    def initialize(vm = nil, state: nil)
      @vm = vm
      @state = state || State.new(modules: {}, module_names: {}, loading: Set.new, pending: [], secondary: [], pumping: false, cleanup: 0, execution_lock: Monitor.new)
    end
    def attach(vm) = @vm = vm
    def module_names = state.module_names
    def native_global = Object

    def origin(ctx)
      scope = ctx.scope
      while scope
        return scope.location if scope.location
        scope = scope.parent
      end
      File.join(Dir.pwd, '<command>')
    end

    def resolve(name, options, ctx, http: false)
      Spoon.fail('TypeError', 'Path must be a string') unless name.is_a?(String)
      drive = options.fetch('drive', '')
      Spoon.fail('TypeError', 'drive must be a string') unless drive.is_a?(String)
      if name.start_with?('http://', 'https://')
        Spoon.fail('ValueError', 'HTTP URL is not valid for this operation') unless http && drive.empty?
        return name
      end
      if name.start_with?('file:')
        uri = URI.parse(name)
        Spoon.fail('ValueError', 'Remote file authority is unsupported') unless [nil, '', 'localhost'].include?(uri.host)
        name = URI::DEFAULT_PARSER.unescape(uri.path)
        name = name[1..] if /\A\/[A-Za-z]:/.match?(name)
      end
      explicit = name[/\A[^\/\\:]+:/] || ''
      Spoon.fail('ValueError', 'Conflicting drive specifications') unless explicit.empty? || drive.empty? || explicit.casecmp?(drive)
      drive = explicit unless explicit.empty?
      windows = /mswin|mingw/.match?(RUBY_PLATFORM)
      Spoon.fail('ValueError', 'Unsupported drive: ' + drive) unless drive.empty? || windows && /\A[A-Za-z]:\z/.match?(drive)
      base = origin(ctx)
      if base.start_with?('http://', 'https://') && drive.empty?
        Spoon.fail('ValueError', 'Local operation requires a local source or explicit drive') unless http
        return URI.join(base, name).to_s
      end
      unless drive.empty?
        rest = explicit.empty? ? name : name[explicit.length..]
        rest = File.dirname(base).sub(/\A[A-Za-z]:/, '').sub(/[\/\\]+\z/, '') + '/' + rest unless rest.start_with?('/', '\\')
        name = drive + rest
      end
      File.expand_path(name, File.dirname(base))
    end

    def request(path, options)
      return File.binread(path) unless path.start_with?('http://', 'https://')
      uri = URI.parse(path)
      headers = options.fetch('headers', {}).dup
      headers.merge!('Cache-Control' => 'no-cache', 'Pragma' => 'no-cache') if options.fetch('reload', false)
      if options.key?('username')
        headers['Authorization'] = 'Basic ' + Base64.strict_encode64(options['username'].to_s + ':' + options.fetch('password', '').to_s)
      end
      headers['Content-Type'] = options['contentType'] if options.key?('contentType')
      data = options['data']
      if data.is_a?(Hash)
        data = Spoon.http_form_encode(data)
        headers['Content-Type'] = 'application/x-www-form-urlencoded' unless headers.keys.any? { |key| key.downcase == 'content-type' }
      end
      data = data.data if data.is_a?(BinaryValue)
      Spoon.fail('TypeError', 'HTTP data must be string, binary or object') unless data.nil? || data.is_a?(String)
      method = options.fetch('method', data.nil? ? 'GET' : 'POST')
      Spoon.fail('ValueError', 'Supported HTTP methods: GET, POST') unless %w[GET POST].include?(method)
      if method == 'GET' && data
        uri.query = [uri.query, data].compact.join('&')
        data = nil
      end
      timeout = options.fetch('timeout', 30000)
      Spoon.fail('ValueError', 'timeout must be positive milliseconds') unless Spoon.kind(timeout) == 'number' && timeout > 0
      10.times do
        request = (method == 'GET' ? Net::HTTP::Get : Net::HTTP::Post).new(uri, headers)
        request.body = data if data
        client = Net::HTTP.new(uri.host, uri.port)
        client.use_ssl = uri.scheme == 'https'
        client.open_timeout = client.read_timeout = timeout / 1000.0
        response = client.request(request)
        if response.is_a?(Net::HTTPRedirection) && response['location']
          next_uri = URI.join(uri, response['location'])
          headers.delete('Authorization') unless [uri.scheme, uri.host, uri.port] == [next_uri.scheme, next_uri.host, next_uri.port]
          uri = next_uri
          next
        end
        Spoon.fail('HTTPError', 'HTTP status ' + response.code) unless response.is_a?(Net::HTTPSuccess)
        return response.body.to_s.b
      end
      Spoon.fail('HTTPError', 'Too many redirects')
    end

    def error_value(error)
      return error if error.is_a?(SpoonError)
      name = case error
             when Errno::ENOENT then 'FileNotFoundError'
             when Errno::EACCES, Errno::EPERM then 'PermissionError'
             when Errno::EISDIR then 'IsADirectoryError'
             when Errno::ENOTDIR then 'NotADirectoryError'
             when EncodingError then 'ValueError'
             when ArgumentError, RangeError then 'ValueError'
             when IOError then 'OSError'
             else error.class.name.split('::').last
             end
      SpoonError.new(name, error.message)
    end

    def io_operation(name, values, ctx)
      if name == 'file_close'
        Spoon.fail('TypeError', 'file_close expects a stream') unless values.length == 1 && values[0].is_a?(Stream)
        values[0].begin_close
        return -> { values[0].close }
      end
      expected = name == 'file_write' ? 3 : 2
      Spoon.fail('TypeError', "#{name} expects #{expected} arguments") unless values.length == expected
      path, options = values
      Stream.validate_options(options)
      options = options.dup
      binary = Stream.parse_mode(options, name == 'file_write' ? 'w' : 'r')[1]
      if name == 'file_open'
        resolved = path.nil? ? nil : resolve(path, options, ctx)
        return -> { Stream.new(vm, resolved, options) }
      end
      resolved = resolve(path, options, ctx, http: name == 'file_request')
      if name == 'file_write'
        data = values[2]
        if data.is_a?(String)
          payload = data.gsub("\n", options['newline'] || "\n").encode(Spoon.text_codec(options.fetch('encoding', 'utf-8')))
        elsif binary && data.is_a?(BinaryValue)
          payload = data.data
        else Spoon.fail('TypeError', 'Invalid data type for file mode')
        end
        return -> { File.binwrite(resolved, payload); data }
      end
      lambda do
        content = request(resolved, options)
        binary ? BinaryValue.new(content) : decode_file(content, options.fetch('encoding', 'utf-8'))
      end
    rescue EncodingError => error
      Spoon.fail('ValueError', error.message)
    end

    def decode_file(bytes, encoding)
      content = Spoon.scalar_text(bytes.dup.force_encoding(Spoon.text_codec(encoding)))
      content = content.delete_prefix("\ufeff") if Spoon.text_codec(encoding) == Encoding::UTF_8
      content.freeze
    end

    def syntax(runtime, name, arguments, ctx)
      if name == 'environ'
        Spoon.fail('TypeError', 'environ accepts no arguments') unless arguments.empty?
        return environ(ctx)
      end
      if name == 'require'
        Spoon.fail('TypeError', 'require expects path and optional options') unless (1..2).cover?(arguments.length)
        values = arguments.map { |item| runtime.evaluate(item, ctx) }
        return require_source(runtime, values[0], values.fetch(1, {}), ctx)
      end
      count = name == 'file_close' ? 1 : name == 'file_write' ? 3 : 2
      Spoon.fail('TypeError', 'Missing I/O arguments') if arguments.length < count
      tail = arguments.drop(count)
      Spoon.fail('SyntaxError', 'Expected clause name and code') unless tail.length.even?
      clauses = {}
      tail.each_slice(2) do |key, code|
        Spoon.fail('SyntaxError', 'Invalid I/O clause') unless %w[success failure catch finally].include?(key) && !clauses.key?(key) && code.is_a?(Array)
        clauses[key] = code
      end
      asynchronous = clauses.key?('success') || clauses.key?('failure')
      Spoon.fail('RuntimeError', 'Cannot start asynchronous work during shutdown') if asynchronous && state.fatal
      values = arguments.take(count).map { |item| runtime.evaluate(item, ctx) }
      operation = io_operation(name, values, ctx)
      return complete(operation, clauses, ctx) unless asynchronous
      check_cancelled
      thread = Thread.new do
        Thread.current.report_on_exception = false
        begin
          [:value, operation.call]
        rescue StandardError => error
          [:error, error_value(error)]
        end
      end
      state.pending << [thread, self, clauses, ctx.with(in_function: false, loop_depth: 0)]
      nil
    end

    def complete(operation, clauses, ctx)
      vm.synchronize { complete_operation(operation, clauses, ctx) }
    end

    def complete_operation(operation, clauses, ctx)
      local = ctx.with
      begin
        begin
          value = operation.call
        rescue StandardError => error
          error = error_value(error)
          raise error unless clauses.key?('failure')
          info = ObjectValue.new('name' => error.name, 'payload' => Spoon.literal(error.payload), 'message' => error.message)
          value = vm.sequence(clauses['failure'], local.with(previous: info, error: error))
        else
          value = vm.sequence(clauses['success'], local.with(previous: value)) if clauses.key?('success')
        end
        local.previous = value
        value
      rescue SpoonError => error
        raise unless clauses.key?('catch')
        vm.sequence(clauses['catch'], local.with(error: error, previous: error.value))
      ensure
        cleanup { vm.sequence(clauses['finally'], local.with) } if clauses.key?('finally')
      end
    end

    def cleanup
      state.cleanup += 1
      yield
    ensure
      state.cleanup -= 1
    end

    def check_cancelled
      return if state.cleanup > 0
      pump unless state.pumping
      raise RuntimeStopped.new(state.fatal) if state.fatal
    end

    def pump
      return if state.pumping
      state.pumping = true
      begin
        state.pending.dup.each do |entry|
          thread, host, clauses, ctx = entry
          next if thread.alive?
          state.pending.delete(entry)
          status, value = thread.value
          if state.fatal
            begin
              value.close if status == :value && value.is_a?(Stream)
            ensure
              cleanup { host.vm.sequence(clauses['finally'], ctx) } if clauses.key?('finally')
            end
            next
          end
          begin
            host.complete(-> { raise value if status == :error; value }, clauses, ctx)
          rescue SpoonError => error
            state.fatal ? state.secondary << error : state.fatal = error
          end
        end
      ensure
        state.pumping = false
      end
    end

    def drain
      until state.pending.empty?
        state.pending[0][0].join
        pump
      end
      if state.fatal
        state.secondary.each { |error| state.fatal.locations << 'During shutdown: ' + error.message }
        raise state.fatal
      end
      nil
    end

    def shutdown
      state.fatal ||= SpoonError.new('CancelledError', 'Interpreter stopped') unless state.pending.empty?
      until state.pending.empty?
        state.pending[0][0].join
        pump
      end
      nil
    end

    def require_source(runtime, name, options, ctx)
      Stream.validate_options(options)
      path = resolve(name, options, ctx, http: true)
      key = /mswin|mingw/.match?(RUBY_PLATFORM) && !path.start_with?('http://', 'https://') ? path.downcase : path
      Spoon.fail('ImportError', 'Circular require: ' + path) if state.loading.include?(key)
      if state.modules.key?(key) && !options.fetch('reload', false)
        state.module_names[name] = state.modules[key]
        return state.modules[key]
      end
      state.loading.add(key)
      begin
        module_vm = Interpreter.new(**runtime.host_options, host: Host.new(state: state))
        module_vm.module_name = name
        module_vm.initializations = runtime.initializations
        module_vm.json_active = runtime.json_active
        runtime.types.each do |type_name, type|
          next unless type.builtin && type.base.nil?
          module_vm.types[type_name] = type
          module_vm.context.scope.values[type_name] = type
        end
        module_vm.compile_default = options.fetch('compile', false)
        module_vm.exec(decode_file(request(path, options), 'utf-8'), path)
        namespace = module_vm.context.scope
        namespace.interpreter = module_vm
        state.modules[key] = namespace
        state.module_names[name] = namespace
        namespace
      ensure
        state.loading.delete(key)
      end
    end

    def import_module(runtime, name, ctx)
      Spoon.fail('TypeError', 'Module name must be string') unless name.is_a?(String)
      if /\A[\p{ID_Start}_][\p{ID_Continue}_]*\z/u.match?(name)
        folder = File.expand_path(File.join(File.dirname(__FILE__), 'modules'))
        source = File.join(folder, name + '.spoon')
        return require_source(runtime, source, {}, ctx) if File.file?(source)
        native = [File.join(folder, name + '.rb'), File.join(folder, name, 'index.rb')].find { |path| File.file?(path) }
        return load_native(runtime, native, ctx, spoon_only: true)[0] if native
      end
      require_source(runtime, name, {}, ctx)
    end

    def load_native(runtime, name, ctx, spoon_only: false)
      path = name.start_with?('.', '/', '\\') || /\A[A-Za-z]:/.match?(name) ? resolve(name, {}, ctx) : name
      before = $LOADED_FEATURES.length
      Kernel.require(path)
      loaded = if File.file?(path)
                 File.expand_path(path)
               else
                 $LOADED_FEATURES.drop(before).reverse.find { |item| item.end_with?('/' + name + '.rb') || item.end_with?('/' + name) } ||
                   $LOADED_FEATURES.find { |item| item.end_with?('/' + name + '.rb') || item.end_with?('/' + name) }
               end
      implementation = loaded && Spoon.registered_module(loaded)
      Spoon.fail('ImportError', 'Spoon native module requires registered spoon_setup: ' + name) if spoon_only && !implementation
      return [Native.new(Object), false] unless implementation
      key = File.expand_path(loaded)
      unless runtime.native_modules.key?(key)
        exports = Namespace.new
        implementation.spoon_setup(Interface.new(runtime, ctx.with(scope: exports), exports))
        runtime.native_modules[key] = exports
      end
      [runtime.native_modules[key], true]
    rescue LoadError => error
      raise SpoonError.new('ImportError', error.message)
    rescue StandardError, SyntaxError => error
      raise if error.is_a?(SpoonError)
      raise SpoonError.new('NativeError', Native.new(error))
    end

    def environ(ctx)
      path = origin(ctx)
      if path.start_with?('http://', 'https://')
        url = URI.parse(path)
        pathname, drive, protocol = url.path, '', url.scheme + ':'
        hostname, port, authority = url.host, url.port == url.default_port ? '' : url.port.to_s, url.authority
        location_origin = protocol + '//' + authority
        href, search, fragment = path, url.query ? '?' + url.query : '', url.fragment ? '#' + url.fragment : ''
      else
        drive = path[/\A[A-Za-z]:/] || ''
        pathname = path.tr('\\', '/').delete_prefix(drive)
        protocol, hostname, port, authority, location_origin = 'file:', '', '', '', nil
        href, search, fragment = 'file://' + pathname, '', ''
      end
      language = (ENV['LC_ALL'] || ENV['LANG'] || 'en').split('.')[0]
      location = ObjectValue.new('protocol' => protocol, 'hostname' => hostname, 'port' => port, 'origin' => location_origin, 'host' => authority, 'pathname' => pathname,
                                 'href' => href, 'search' => search, 'hash' => fragment, 'name' => File.basename(pathname), 'path' => File.dirname(pathname) + '/', 'drive' => drive)
      ObjectValue.new('version' => VERSION, 'system' => 'Ruby', 'platform' => RUBY_PLATFORM, 'platform_version' => RUBY_VERSION, 'user_agent' => nil,
                      'language' => language, 'languages' => ArrayValue.new([language]), 'location' => location)
    end
  end

  class Interpreter
    def host_options = {stdin: @stdin, stdout: @stdout, stderr: @stderr, prompt: @prompt, confirm: @confirm, alert: @alert}
  end
end

module Spoon
  class Stream
    attr_reader :binary, :encoding, :newline, :path, :mode

    def self.parse_mode(options, default = 'r')
      raw = options.fetch('mode', default)
      Spoon.fail('TypeError', 'mode must be a string') unless raw.is_a?(String)
      binary = raw.include?('b')
      basic = raw.delete('b')
      basic = default.delete('b') if basic.empty?
      Spoon.fail('ValueError', 'Invalid mode') unless raw.count('b') <= 1 && %w[r w a r+ w+ a+].include?(basic)
      [basic, binary]
    end

    def self.validate_options(options)
      Spoon.fail('TypeError', 'Options must be an object') unless options.is_a?(Hash)
      encoding = options.fetch('encoding', 'utf-8')
      Spoon.fail('TypeError', 'Encoding must be string') unless encoding.is_a?(String)
      unless parse_mode(options)[1] && %w[byte_escape base16 base32 base64 percent_encode].include?(encoding.downcase)
        Spoon.text_codec(encoding)
      end
      Spoon.fail('ValueError', 'Invalid newline') unless [nil, "\n", "\r", "\r\n"].include?(options['newline'])
    rescue ArgumentError => error
      Spoon.fail('ValueError', error.message)
    end

    def initialize(vm, path, options)
      self.class.validate_options(options)
      @vm, @path, @encoding, @newline = vm, path, options.fetch('encoding', 'utf-8'), options['newline']
      @mode, @binary = self.class.parse_mode(options, path.nil? ? 'w+' : 'r')
      @readable, @writable = mode.start_with?('r') || mode.include?('+'), mode.start_with?('w', 'a') || mode.include?('+')
      @closed, @closing, @dirty, @position, @lock = false, false, false, 0, Monitor.new
      if binary
        @raw = path.nil? ? StringIO.new(''.b) : File.open(path, mode + 'b')
        @raw.seek(0, IO::SEEK_END) if mode.start_with?('a')
      else
        @text = ''.dup
        if path
          if mode.start_with?('w')
            File.binwrite(path, '')
          elsif mode.start_with?('a')
            File.open(path, 'ab') { }
            @text = vm.host.decode_file(File.binread(path), encoding).dup
          else
            @text = vm.host.decode_file(File.binread(path), encoding).dup
          end
        end
        @position = @text.length if mode.start_with?('a')
      end
    end

    def spoon_stream? = true
    def spoon_method(name)
      return nil unless METHOD_SIGNATURES['stream'].key?(name)
      MethodFunction.new('stream', name)
    end

    def check(reading: false, writing: false)
      Spoon.fail('ValueError', 'Stream is closed or closing') if @closed || @closing
      Spoon.fail('UnsupportedOperation', 'Stream mode does not permit this operation') if reading && !@readable || writing && !@writable
    end

    def invoke(name, *arguments)
      @lock.synchronize do
        return @closed if name == 'is_closed'
        check
        public_send(name, *arguments)
      end
    rescue IOError, SystemCallError, EncodingError => error
      raise @vm.host.error_value(error)
    end

    def is_readable = @readable
    def is_writable = @writable
    def is_seekable = true
    def tell = binary ? @raw.pos : @position
    def seek(offset)
      offset = Spoon.integer(offset)
      Spoon.fail('ValueError', 'Negative offset') if offset < 0
      binary ? @raw.seek(offset) : @position = offset
      offset
    end

    def size_argument(size)
      size = Spoon.integer(size)
      Spoon.fail('ValueError', 'Invalid read size') if size < -1
      size
    end

    def read(size = -1)
      check(reading: true)
      size = size_argument(size)
      if binary
        data = size == -1 ? @raw.read : @raw.read(size)
        return BinaryValue.new(data || ''.b)
      end
      count = size == -1 ? [@text.length - @position, 0].max : size
      result = @text[@position, count] || ''
      @position += result.length
      result.freeze
    end

    def read_all
      check(reading: true)
      previous = tell
      begin
        seek(0)
        read
      ensure
        seek(previous)
      end
    end

    def read_line(size = -1)
      check(reading: true)
      size = size_argument(size)
      start = tell
      result, count = ''.dup, 0
      result.force_encoding(Encoding::ASCII_8BIT) if binary
      while size < 0 || count < size
        part = binary ? @raw.read(1) : read(1)
        break if part.nil? || part.empty?
        result << part; count += 1
        if newline.nil?
          break if part == "\n"
          if part == "\r"
            if size < 0 || count < size
              after_cr = tell
              following = binary ? @raw.read(1) : read(1)
              following == "\n" ? result << following : seek(after_cr)
            end
            break
          end
        elsif ["\n", "\r"].include?(newline)
          break if part == newline
        elsif result.end_with?("\r\n")
          break
        end
      end
      text = binary ? @vm.binary_string(BinaryValue.new(result), encoding) : result
      (newline.nil? ? text.gsub(/\r\n|\r|\n/, "\n") : text.gsub(newline, "\n")).freeze
    rescue SpoonError, EncodingError
      seek(start)
      raise
    end

    def encode(data)
      if data.is_a?(String)
        text = newline.nil? ? data : data.gsub("\n", newline)
        return binary ? @vm.binary_construct(text, encoding).data : text
      end
      return data.data if binary && data.is_a?(BinaryValue)
      Spoon.fail('TypeError', 'Expected string, or binary for a binary stream')
    end

    def write(data)
      check(writing: true)
      text = encode(data)
      if binary
        @raw.seek(0, IO::SEEK_END) if mode.start_with?('a')
        count = @raw.write(text)
      else
        @position = @text.length if mode.start_with?('a')
        @text << "\0" * (@position - @text.length) if @position > @text.length
        @text[@position, text.length] = text
        @position += text.length
        count = text.length
      end
      @dirty = true
      count
    end

    def write_all(data)
      check(writing: true)
      Spoon.fail('UnsupportedOperation', 'Cannot replace an append stream') if mode.start_with?('a')
      text = encode(data)
      seek(0)
      binary ? @raw.truncate(0) : @text.clear
      count = write(binary ? BinaryValue.new(text) : text)
      seek(0)
      count
    end

    def truncate(size)
      check(writing: true)
      Spoon.fail('UnsupportedOperation', 'Cannot truncate an append stream') if mode.start_with?('a')
      size = Spoon.integer(size)
      Spoon.fail('ValueError', 'Negative size') if size < 0
      previous = tell
      begin
        if binary
          @raw.truncate(size)
        elsif size > @text.length
          @text << "\0" * (size - @text.length)
        else
          @text = @text[0, size]
        end
        @dirty = true
        size
      ensure
        seek(previous)
      end
    end

    def flush
      @raw.flush if binary && @writable
      nil
    end

    def begin_close
      @lock.synchronize do
        return if @closed
        Spoon.fail('ValueError', 'Close is already in progress') if @closing
        @closing = true
      end
    end

    def close
      @lock.synchronize do
        return if @closed
        @closing = true
        begin
          File.binwrite(path, @text.encode(Spoon.text_codec(encoding))) if !binary && path && @writable && @dirty
          @raw.close if binary
          @closed = true
        ensure
          @closing = false
        end
      end
      nil
    end
  end

  class StandardStream < Stream
    def initialize(vm, raw, name)
      @vm, @raw, @name, @binary, @newline = vm, raw, name, false, nil
      @readable, @writable = name == 'stdin', name != 'stdin'
      @closed, @closing, @lock = false, false, Monitor.new
      @encoding = raw.respond_to?(:external_encoding) ? raw.external_encoding : Encoding::UTF_8
      @seekable = raw.is_a?(StringIO) || raw.respond_to?(:stat) && raw.stat.file?
    end
    def is_seekable = @seekable
    def require_seek
      Spoon.fail('UnsupportedOperation', 'Standard stream is not seekable') unless @seekable
    end
    def tell
      require_seek
      @raw.pos
    end
    def seek(offset)
      require_seek
      offset = Spoon.integer(offset)
      Spoon.fail('ValueError', 'Negative offset') if offset < 0
      @raw.seek(offset)
      offset
    end
    def read(size = -1)
      check(reading: true)
      size = size_argument(size)
      if size == -1
        text = @raw.read
      else
        text = ''.dup
        while text.length < size && (char = @raw.getc)
          text << Spoon.scalar_text(char)
        end
      end
      Spoon.scalar_text(text || '').freeze
    end
    def read_all
      return read unless @seekable
      super
    end
    def read_line(size = -1)
      check(reading: true)
      size = size_argument(size)
      result = ''.dup
      while size < 0 || result.length < size
        char = @raw.getc
        break unless char
        if char == "\r"
          if size < 0 || result.length + 1 < size
            following = @raw.getc
            @raw.ungetc(following) if following && following != "\n"
          end
          result << "\n"
          break
        end
        result << char
        break if char == "\n"
      end
      Spoon.scalar_text(result).freeze
    end
    def write(data)
      check(writing: true)
      Spoon.fail('TypeError', 'Expected string') unless data.is_a?(String)
      @raw.write(data)
      data.length
    end
    def write_all(data)
      check(writing: true)
      require_seek
      Spoon.fail('TypeError', 'Expected string') unless data.is_a?(String)
      seek(0); @raw.truncate(0)
      count = write(data)
      seek(0)
      count
    end
    def truncate(size)
      check(writing: true)
      require_seek
      size = Spoon.integer(size)
      Spoon.fail('ValueError', 'Negative size') if size < 0
      @raw.truncate(size)
      size
    end
    def flush
      @raw.flush
      nil
    end
    def begin_close = Spoon.fail('UnsupportedOperation', 'Cannot close a standard stream')
    def close = begin_close
  end
end

module Spoon
  class Interpreter
    def native_builtin_method(name, value, options, ctx)
      raw = value.is_a?(Native) ? value.value : value
      case name
      when 'to_string' then '`' + Spoon.native_display(raw) + '`'
      when 'is_array' then raw.is_a?(Array)
      when 'is_object' then raw.is_a?(Hash)
      when 'is_callable' then raw.respond_to?(:call)
      when 'to_spoon'
        result = normalized(raw)
        fail('TypeError', 'Native value has no Spoon data representation') if result.is_a?(Native)
        result
      when 'can_convert'
        type = case raw
               when Array then types['array']
               when Hash then raw.keys.all? { |key| key.is_a?(String) } ? types['object'] : nil
               else value_type(incoming(raw)) unless incoming(raw).is_a?(Native)
               end
        type_values(options.length == 1 ? options[0] : options, ctx).include?(type)
      when 'to_iterator'
        fail('NativeError', 'Host value is not iterable') unless raw.respond_to?(:each)
        IteratorValue.new(Enumerator.new { |output| raw.each { |item| output << incoming(item) } })
      else fail('KeyError', 'Unknown native type member')
      end
    end
  end
end

module Spoon
  def self.readonly(value)
    case value
    when Array then value.map { |item| readonly(item) }.freeze
    when Hash then value.to_h { |key, item| [key, readonly(item)] }.freeze
    when String then value.dup.freeze
    else value
    end
  end

  class Interpreter
    def dumps(value)
      code = call(member(value, 'to_json_code', '.', context), [value, true], {}, context)
      validate_code(code)
      Spoon.dumps(['spoon', code])
    end
  end

  def self.report_error(error, stderr)
    if error.is_a?(SpoonError)
      stderr.puts(error.name + (error.payload.empty? ? '' : ': ' + error.payload.map { |item| display(item) }.join(' ')))
      error.locations.reverse_each { |location| stderr.puts(location) }
    else
      stderr.puts(error.class.name.split('::').last + ': ' + error.message)
    end
  end

  def self.repl(vm, stdin: $stdin, stdout: $stdout, stderr: $stderr)
    buffer = ''.dup
    while true
      stdout.print(buffer.empty? ? 'spoon> ' : '... ') if stdin.tty?
      line = stdin.gets
      break if line.nil?
      buffer << line
      begin
        loads(buffer)
      rescue JSON5DecodeError => error
        next if error.message.match?(/Unterminated|Unclosed|Expected.*end|Unexpected end/i)
      end
      begin
        value = vm.command(buffer, '<repl>')
        vm.drain
        stdout.puts(display(value))
      rescue RuntimeStopped => stopped
        report_error(stopped.error, stderr)
        break
      rescue SpoonError, JSON5DecodeError => error
        report_error(error, stderr)
      ensure
        buffer = ''.dup
      end
    end
    nil
  end

  def self.cli(argv = ARGV, stdin: $stdin, stdout: $stdout, stderr: $stderr)
    require 'optparse'
    options = {}
    parser = OptionParser.new do |config|
      config.banner = 'Usage: ruby spoon.rb [-i] [-c CODE | FILE] [--parse]'
      config.on('-c CODE', 'Execute Spoon code') { |source| options[:code] = source }
      config.on('--parse', 'Print the decoded JSON tree without executing') { options[:parse] = true }
      config.on('-i', 'Enter the interactive interpreter after execution') { options[:interactive] = true }
      config.on('--version', 'Print the Spoon version') { stdout.puts(VERSION); return 0 }
      config.on('-h', '--help', 'Show this help') { stdout.puts(config); return 0 }
    end
    arguments = argv.dup
    parser.parse!(arguments)
    raise OptionParser::InvalidArgument, 'Provide code or one file' if arguments.length > 1 || options[:code] && !arguments.empty?
    vm = Interpreter.new(stdin: stdin, stdout: stdout, stderr: stderr)
    begin
      if options[:code] || !arguments.empty? || !stdin.tty? && !options[:interactive]
        label = arguments[0] || '<command>'
        source = options[:code] || (arguments.empty? || arguments[0] == '-' ? stdin.read : File.read(arguments[0], encoding: 'bom|utf-8'))
        if options[:parse]
          stdout.puts(dumps(loads(source, label), indent: 2))
        else
          value = vm.exec(source, label)
          vm.drain
          stdout.puts(display(value))
        end
      else
        options[:interactive] = true
      end
      repl(vm, stdin: stdin, stdout: stdout, stderr: stderr) if options[:interactive] && !options[:parse]
      0
    rescue RuntimeStopped => stopped
      report_error(stopped.error, stderr)
      1
    rescue SpoonError, JSON5DecodeError, SystemCallError, EncodingError => error
      report_error(error, stderr)
      1
    ensure
      vm.host.shutdown
    end
  rescue OptionParser::ParseError => error
    stderr.puts(error.message)
    stderr.puts(parser)
    2
  end
end

exit Spoon.cli if __FILE__ == $PROGRAM_NAME
