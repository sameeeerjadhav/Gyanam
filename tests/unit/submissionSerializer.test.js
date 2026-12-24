import { describe, it, expect } from 'vitest';
import { serializeSubmission } from '../../gyanamexam/src/utils/submissionSerializer.js';

describe('submissionSerializer', () => {
  it('serializes valid exam state with defaults in Node environment', () => {
    const startMs = Date.UTC(2026, 11, 24, 10, 0, 0);
    const out = serializeSubmission({
      studentId: 'GIIT202622',
      examId: '50',
      startTime: startMs,
      duration: 1490,
      questions: [
        { id: 'q1', answer: 'b', markedForReview: true, timeSpent: 12 },
        { id: 'q2' },
      ],
      security: {
        tabSwitchCount: 1,
        fullScreenExitCount: 0,
        events: [{ type: 'tab_switch', timestamp: '2026-12-24T10:05:00Z' }],
      },
    });

    expect(out.submissionId).toMatch(/^sub_\d+_/);
    expect(out.studentId).toBe('GIIT202622');
    expect(out.startTime).toBe(new Date(startMs).toISOString());
    expect(out.duration).toBe(1490);
    expect(out.answers).toEqual([
      { questionId: 'q1', answer: 'b', markedForReview: true, timeSpent: 12 },
      { questionId: 'q2', answer: null, markedForReview: false },
    ]);
    expect(out.security.tabSwitchCount).toBe(1);
    expect(out.security.events[0].questionIndex).toBeNull();
    // Node 26 exposes globalThis.navigator (ua="Node.js/26"), yielding 'Unknown'; older Node yields 'Node.js'
    expect(['Node.js', 'Unknown']).toContain(out.metadata.browser);
    expect(out.metadata.screenResolution).toBe('Unknown');
  });

  it('rejects invalid or incomplete examState objects', () => {
    expect(() => serializeSubmission(null)).toThrow(/object/);
    expect(() => serializeSubmission({ examId: '1', startTime: 1, questions: [] })).toThrow(/studentId/);
    expect(() => serializeSubmission({ studentId: 'S1', startTime: 1, questions: [] })).toThrow(/examId/);
    expect(() => serializeSubmission({ studentId: 'S1', examId: '1', questions: [] })).toThrow(/startTime/);
    expect(() => serializeSubmission({ studentId: 'S1', examId: '1', startTime: 1, questions: 'bad' })).toThrow(/array/);
  });
});
