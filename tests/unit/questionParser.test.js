import { describe, it, expect } from 'vitest';
import { parseQuestion, formatQuestion } from '../../gyanamexam/src/utils/questionParser.js';

const validQuestion = () => ({
  id: 'q-1',
  type: 'multiple-choice-single',
  text: 'What is 2 + 2?',
  options: [
    { id: 'a', text: '3', order: 1 },
    { id: 'b', text: '4', order: 2 },
  ],
  correctAnswer: 'b',
  marks: 1,
  negativeMarks: 0,
  difficulty: 'easy',
  topic: 'Arithmetic',
  metadata: { source: 'bank-1' },
});

describe('questionParser', () => {
  it('parses and formats a valid question without mutating metadata', () => {
    const input = validQuestion();
    const parsed = parseQuestion(input);
    input.metadata.source = 'changed';
    expect(parsed.metadata.source).toBe('bank-1');
    expect(formatQuestion(parsed)).toEqual(parsed);
  });

  it('accepts all three valid question types', () => {
    for (const type of ['multiple-choice-single', 'multiple-choice-multiple', 'true-false']) {
      expect(parseQuestion({ ...validQuestion(), type }).type).toBe(type);
    }
  });

  it('rejects empty options, invalid type, negative marks, invalid difficulty, and null metadata', () => {
    expect(() => parseQuestion(null)).toThrow(/object/);
    expect(() => parseQuestion({ ...validQuestion(), type: 'essay' })).toThrow(/type/);
    expect(() => parseQuestion({ ...validQuestion(), options: [] })).toThrow(/empty/);
    expect(() => parseQuestion({ ...validQuestion(), marks: -2 })).toThrow(/marks/);
    expect(() => parseQuestion({ ...validQuestion(), negativeMarks: -1 })).toThrow(/negativeMarks/);
    expect(() => parseQuestion({ ...validQuestion(), difficulty: 'extreme' })).toThrow(/difficulty/);
    expect(() => parseQuestion({ ...validQuestion(), metadata: null })).toThrow(/metadata/);
  });

  it('rejects malformed option entries', () => {
    expect(() => parseQuestion({
      ...validQuestion(),
      options: [{ id: 'a', text: 'Missing order' }],
    })).toThrow(/order/);
  });
});
